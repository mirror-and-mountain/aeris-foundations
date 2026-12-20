<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEditorAccess;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareHostnameManager;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use Throwable;

class EnvironmentDeletionCleanup
{
    /**
     * Create the cleanup service.
     *
     * @param  CloudflareHostnameManager  $hostnames  The prepared hostname manager.
     * @param  CloudflareRouting  $routing  The owned route manager.
     * @return void
     */
    public function __construct(private CloudflareHostnameManager $hostnames, private CloudflareRouting $routing) {}

    /**
     * Recognize an environment fenced for local-mode migration routing cleanup.
     *
     * @param  SiteEnvironment  $environment  The locked environment.
     * @return bool Whether routing creation and reconciliation must remain fenced.
     */
    public static function isLocalMigration(SiteEnvironment $environment): bool
    {
        $action = $environment->worker_action_pending ?? '';
        if (! str_starts_with($action, 'recovery:')) {
            return false;
        }
        $recovery = SiteRecovery::find(substr($action, strlen('recovery:')));

        return $recovery === null || $recovery->site_id !== $environment->site_id
            || ($recovery->kind === 'migration' && ($recovery->routing['address_mode'] ?? null) === 'local');
    }

    /**
     * Remove owned resources before fencing the worker deletion request.
     *
     * @param  int  $environmentId  The authorized environment.
     * @param  string  $fence  Its exclusive cleanup reservation.
     * @param  bool  $retainFenceOnFailure  Keep a durable cleanup reservation for automatic retry.
     * @return int The revision reserved for worker deletion.
     */
    public function prepareWorkerDeletion(int $environmentId, string $fence, bool $retainFenceOnFailure = false): int
    {
        try {
            app(CloudflareEditorAccess::class)->removeSSH($environmentId, $fence);
            foreach (CloudflareHostname::where('site_environment_id', $environmentId)->orderBy('id')->get() as $record) {
                $this->hostnames->deleteForEnvironment($record, $fence);
            }
            foreach (CloudflareRoute::where('site_environment_id', $environmentId)->orderBy('id')->get() as $route) {
                if (! in_array($route->kind, ['site', 'editor'], true)) {
                    throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.an-unmatched-custom-or-unrecognized-route-requires'));
                }
                $this->routing->removeForDeletion($route, $fence);
            }

            return DB::transaction(function () use ($environmentId, $fence): int {
                $environment = SiteEnvironment::lockForUpdate()->findOrFail($environmentId);
                if ($environment->worker_action_pending !== $fence || $environment->worker_deletion_pending
                    || CloudflareHostname::where('site_environment_id', $environmentId)->exists()
                    || CloudflareRoute::where('site_environment_id', $environmentId)->exists()
                    || CloudflareSSHHostname::where('site_environment_id', $environmentId)->exists()) {
                    throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.environment-routing-changed-during-cleanup'));
                }
                $environment->update(['worker_action_pending' => null, 'worker_deletion_pending' => true,
                    'status_revision' => $environment->status_revision + 1]);

                return $environment->status_revision;
            });
        } catch (Throwable $exception) {
            if (! $retainFenceOnFailure) {
                SiteEnvironment::whereKey($environmentId)->where('worker_action_pending', $fence)
                    ->where('worker_deletion_pending', false)->update(['worker_action_pending' => null]);
            }
            throw $exception;
        }
    }

    /**
     * Remove approved source routing without changing placements or deletion fences.
     *
     * The caller must hold the site-recovery lock and verify both workers immediately
     * before calling. The transaction retains all reservations if cleanup is uncertain.
     *
     * @param  SiteRecovery  $recovery  The verified running migration snapshot.
     * @return void
     */
    public function removeForMigration(SiteRecovery $recovery): void
    {
        $routing = DB::transaction(function () use ($recovery): array {
            self::assertApprovedMigration($recovery, ! ($recovery->routing['local_cleanup_complete'] ?? false));
            $ids = array_column($recovery->environments, 'environment_id');
            if ($recovery->routing['local_cleanup_complete'] ?? false) {
                if (CloudflareHostname::whereIn('site_environment_id', $ids)->exists()
                    || CloudflareRoute::whereIn('site_environment_id', $ids)->exists()
                    || CloudflareSSHHostname::whereIn('site_environment_id', $ids)->exists()) {
                    throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.routing-reappeared-after-the-migration-cleanup'));
                }

                return $recovery->routing;
            }
            foreach (CloudflareHostname::whereIn('site_environment_id', $ids)->orderBy('id')->get() as $record) {
                $this->hostnames->deleteForMigration($record, $recovery);
            }
            foreach (CloudflareSSHHostname::whereIn('site_environment_id', $ids)->orderBy('id')->get() as $record) {
                app(CloudflareEditorAccess::class)->removeSSH($record->site_environment_id, 'recovery:'.$recovery->id);
            }
            foreach (CloudflareRoute::whereIn('site_environment_id', $ids)->orderBy('id')->get() as $route) {
                if ($route->kind !== 'site') {
                    throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.an-unmatched-custom-or-unrecognized-route-requires'));
                }
                $this->routing->removeForMigration($route, $recovery);
            }
            if (CloudflareHostname::whereIn('site_environment_id', $ids)->exists()
                || CloudflareRoute::whereIn('site_environment_id', $ids)->exists()
                || CloudflareSSHHostname::whereIn('site_environment_id', $ids)->exists()) {
                throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.migration-routing-cleanup-was-not-confirmed'));
            }
            $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
            $routing = $current->routing;
            $routing['local_cleanup_complete'] = true;
            $current->update(['routing' => $routing]);

            return $routing;
        });
        $recovery->setAttribute('routing', $routing);
    }

    /**
     * Lock and validate an approved migration and its immutable source reservations.
     *
     * @param  SiteRecovery  $recovery  The caller's verified recovery snapshot.
     * @param  bool  $requireRoutes  Require every original route before cleanup starts.
     * @return void
     */
    public static function assertApprovedMigration(SiteRecovery $recovery, bool $requireRoutes = false): void
    {
        $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
        $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
        $destination = WorkerConnection::lockForUpdate()->findOrFail($current->destination_worker_id);
        if ($current->site_id !== $recovery->site_id || $current->kind !== 'migration' || $current->state !== 'running'
            || $recovery->kind !== $current->kind || $recovery->state !== $current->state
            || $current->destination_worker_id !== $recovery->destination_worker_id || $destination->cloudflare_enabled
            || $current->environments !== $recovery->environments || $current->routing !== $recovery->routing
            || ($current->routing['address_mode'] ?? null) !== 'local'
            || ! is_array($current->environments) || ! array_is_list($current->environments) || $current->environments === []
            || ! is_array($current->routing['routes'] ?? null) || ! array_is_list($current->routing['routes'])) {
            throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.the-approved-local-migration-changed-or-is'));
        }
        $environments = $site->environments()->orderBy('id')->lockForUpdate()->get();
        $entries = collect($current->environments);
        $ids = $entries->pluck('environment_id')->all();
        if (count($ids) !== count(array_unique($ids)) || count($ids) !== $environments->count()) {
            throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.the-migration-environment-reservations-changed'));
        }
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.the-migration-environment-reservation-is-invalid'));
            }
            $environment = $environments->firstWhere('id', $entry['environment_id'] ?? null);
            $result = $entry['result'] ?? null;
            if (! $environment || ! $environment->worker_claim_confirmed
                || $environment->worker_action_pending !== 'recovery:'.$current->id || $environment->worker_deletion_pending
                || $environment->pending_url !== null || $environment->worker_connection_id !== ($entry['worker_id'] ?? null)
                || $environment->worker_connection_id === $destination->id || $environment->worker_site_slug !== ($entry['slug'] ?? null)
                || $environment->name !== ($entry['name'] ?? null) || $environment->url !== ($entry['url'] ?? null)
                || $environment->port !== ($entry['port'] ?? null) || ($entry['cleaned'] ?? null) !== true
                || ! in_array($entry['restore_status'] ?? 'ready', ['ready', 'stopped'], true)
                || ! is_array($result) || ($result['status'] ?? null) !== ($entry['restore_status'] ?? 'ready')
                || ($result['slug'] ?? null) !== $environment->worker_site_slug
                || ! is_int($result['port'] ?? null) || $result['port'] < 1024 || $result['port'] > 65535
                || ($result['url'] ?? null) !== 'http://localhost:'.$result['port']) {
                throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.a-source-placement-or-restored-destination-changed'));
            }
        }
        $snapshots = collect($current->routing['routes']);
        if ($snapshots->contains(fn ($route) => ! is_array($route) || ! isset($route['id'], $route['site_environment_id']))
            || $snapshots->pluck('id')->unique()->count() !== $snapshots->count()) {
            throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.the-migration-route-snapshot-is-invalid'));
        }
        $routes = CloudflareRoute::whereIn('site_environment_id', $ids)->orderBy('id')->lockForUpdate()->get();
        if ($requireRoutes && $routes->count() !== $snapshots->count()) {
            throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.the-original-migration-route-reservations-changed'));
        }
        foreach ($routes as $route) {
            $original = $snapshots->firstWhere('id', $route->id);
            if ($original === null || ! in_array($route->kind, ['site', 'custom'], true)
                || ! in_array($route->state, ['configured', 'cleanup_deleting'], true)
                || $route->site_environment_id !== $original['site_environment_id']
                || $route->cloudflare_deployment_id !== ($original['cloudflare_deployment_id'] ?? null)
                || $route->kind !== ($original['kind'] ?? null) || $route->hostname !== ($original['hostname'] ?? null)
                || $route->origin !== ($original['origin'] ?? null) || $route->origin_request !== ($original['origin_request'] ?? null)
                || ($original['dns_id'] ?? null) !== $route->dns_id
                || $route->deployment->worker_connection_id !== $environments->firstWhere('id', $route->site_environment_id)?->worker_connection_id) {
                throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.a-migration-route-changed-before-cleanup'));
            }
        }
        $hostnames = CloudflareHostname::with('domain')->whereIn('site_environment_id', $ids)->orderBy('id')->lockForUpdate()->get();
        foreach ($hostnames as $hostname) {
            $environment = $environments->firstWhere('id', $hostname->site_environment_id);
            $custom = $routes->first(fn ($route) => $route->site_environment_id === $hostname->site_environment_id
                && $route->kind === 'custom' && $route->hostname === $hostname->domain?->hostname);
            $target = $routes->first(fn ($route) => $route->site_environment_id === $hostname->site_environment_id
                && $route->kind === 'site' && $route->hostname === $hostname->target_hostname);
            if ($environment === null || $hostname->domain?->organization_id !== $site->organization_id
                || ! in_array($hostname->state, ['recorded', 'cleanup_deleting', 'cleanup_ingress'], true)
                || $hostname->remote_id === null || $target === null || $target->deployment->zone_id !== $hostname->zone_id
                || ($custom === null && $hostname->state !== 'cleanup_ingress')
                || ($custom !== null && $custom->cloudflare_deployment_id !== $target->cloudflare_deployment_id)) {
                throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.a-prepared-migration-hostname-is-unresolved-or'));
            }
        }
        foreach ($routes->where('kind', 'custom') as $route) {
            if (! $hostnames->contains(fn ($hostname) => $hostname->site_environment_id === $route->site_environment_id
                && $hostname->domain?->hostname === $route->hostname)) {
                throw new CloudflareOperationException(Copy::text('messages.sites.environments.deletion.a-custom-migration-route-has-no-prepared'));
            }
        }
    }
}
