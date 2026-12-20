<?php

namespace MM\Aeris\Demos\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Demos\Jobs\RunDemoBackupCleanup;
use MM\Aeris\Demos\Jobs\RunDemoCleanup;
use MM\Aeris\Demos\Models\DemoCredential;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class DemoCleanup
{
    /**
     * Queue overdue cleanup without duplicating an existing cleanup job.
     *
     * @return void
     */
    public function dispatchDue(): void
    {
        DemoRequest::query()->where('phase', '!=', 'cleaned')
            ->where(function ($query): void {
                $query->whereIn('state', ['failed', 'unknown'])
                    ->orWhere(fn ($query) => $query->where('state', 'ready')->where('expires_at', '<=', now()))
                    ->orWhere(fn ($query) => $query->whereIn('state', ['queued', 'running'])->where('provision_by', '<=', now()));
            })->chunkById(100, function ($requests): void {
                foreach ($requests as $request) {
                    RunDemoCleanup::dispatch($request->id);
                }
            });
        SiteBackup::where('provenance', 'demo')->whereIn('state', ['ready', 'failed'])
            ->whereNotIn('id', DemoRequest::whereNotNull('backup_id')->select('backup_id'))
            ->chunkById(100, function ($backups): void {
                foreach ($backups as $backup) {
                    RunDemoBackupCleanup::dispatch($backup->id);
                }
            });
    }

    /**
     * Remove an unreferenced demo source backup through the standard safety checks.
     *
     * @param  SiteBackup  $backup  Settled demo snapshot.
     * @return void
     */
    public function cleanBackup(SiteBackup $backup): void
    {
        $backup = $backup->fresh();
        if ($backup !== null && $backup->provenance === 'demo'
            && in_array($backup->state, ['ready', 'failed'], true)
            && ! DemoRequest::where('backup_id', $backup->id)->exists()) {
            app(SiteBackups::class)->delete($backup);
        }
    }

    /**
     * Reconcile an expired or failed demo without releasing uncertain reservations.
     *
     * @param  DemoRequest  $request  Durable demo request.
     * @return bool Whether cleanup was confirmed complete.
     */
    public function advance(DemoRequest $request): bool
    {
        try {
            return Cache::lock('demo-request:'.$request->id, 1100)->block(5, function () use ($request): bool {
                $demo = DemoRequest::findOrFail($request->id);
                if ($demo->phase === 'cleaned') {
                    return true;
                }
                if (in_array($demo->state, ['queued', 'running'], true) && ! $demo->provision_by->isFuture()) {
                    $demo->update(['state' => 'failed', 'error' => 'Demo provisioning timed out; cleanup is pending.']);
                }
                if (! in_array($demo->state, ['failed', 'unknown'], true)
                    && ! ($demo->state === 'ready' && $demo->expires_at !== null && ! $demo->expires_at->isFuture())) {
                    return false;
                }
                $site = Site::findOrFail($demo->site_id);
                $environment = $site->rootEnvironment;
                if ($site->organization_id === null || $site->slug !== $demo->slug || $environment === null
                    || $site->environments()->count() !== 1 || $environment->name !== 'development'
                    || $environment->worker_connection_id !== $demo->worker_connection_id
                    || $environment->worker_site_slug !== $demo->slug) {
                    throw new RuntimeException('The demo cleanup reservation no longer matches its destination.');
                }
                $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($demo->worker_connection_id));
                $status = $worker->inspectRestore($demo->slug, $demo->restore_id);
                if ($status !== null && in_array($status['state'], ['queued', 'running'], true)) {
                    return false;
                }
                if ($status === null) {
                    $backup = SiteBackup::findOrFail($demo->backup_id);
                    if (is_int($backup->size) && $backup->size > 0
                        && is_string($backup->sha256) && preg_match('/\A[a-f0-9]{64}\z/', $backup->sha256)) {
                        if ($worker->cancelThemeSeedUpload($demo->restore_id, $backup->size, $backup->sha256)) {
                            return false;
                        }
                    } elseif ($demo->phase !== 'backup' || DemoCredential::whereKey($demo->id)->whereNotNull('submission_started_at')->exists()) {
                        throw new RuntimeException('The demo restore receipt is unavailable; cleanup remains fenced.');
                    }
                } else {
                    $worker->deleteRestoreUpload($demo->restore_id);
                }
                try {
                    $remote = $worker->getSite($demo->slug);
                } catch (RuntimeException $exception) {
                    if ($exception->getCode() !== 404) {
                        throw $exception;
                    }
                    $remote = null;
                }
                if ($remote !== null) {
                    if (($remote['is_demo'] ?? null) !== true || ($remote['theme_slug'] ?? null) !== $demo->source_slug
                        || ($remote['environment'] ?? null) !== 'development' || ($remote['url'] ?? null) !== $demo->url
                        || ($remote['resources'] ?? null) != $demo->resources
                        || ($demo->worker_size_id !== null && ($remote['size_id'] ?? null) !== $demo->worker_size_id)
                        || ($environment->worker_claim_confirmed && $remote['port'] !== $environment->port)) {
                        throw new RuntimeException('The worker site does not match the reserved demo.');
                    }
                    $deadline = CarbonImmutable::parse($remote['demo_expires_at'] ?? $remote['demo_provision_by']);
                    if ($deadline->isFuture() || ! in_array($remote['status'], ['stopped', 'removed', 'purge_failed'], true)) {
                        return false;
                    }
                } elseif (! $environment->worker_deletion_pending
                    && ($status !== null || CloudflareRoute::where('site_environment_id', $environment->id)->exists()
                        || CloudflareHostname::where('site_environment_id', $environment->id)->exists())) {
                    throw new RuntimeException('The worker demo is missing after a restore was recorded or while owned routing remains unresolved.');
                }
                $hostname = parse_url($demo->url, PHP_URL_HOST);
                if (! is_string($hostname) || $hostname === '') {
                    throw new RuntimeException('The reserved demo hostname is invalid.');
                }
                foreach (CloudflareRoute::with('deployment')->where('site_environment_id', $environment->id)->get() as $route) {
                    if ($route->kind !== 'site' || $route->hostname !== $hostname
                        || $route->deployment?->worker_connection_id !== $demo->worker_connection_id
                        || ! $environment->worker_claim_confirmed || $route->origin !== 'http://localhost:'.$environment->port) {
                        throw new RuntimeException('The demo route does not match the reserved destination.');
                    }
                }
                if (CloudflareHostname::where('site_environment_id', $environment->id)->exists()) {
                    throw new RuntimeException('An unexpected custom hostname requires inspection before demo cleanup.');
                }
                $fence = 'cleanup:'.$demo->id;
                $environment = DB::transaction(function () use ($demo, $environment, $fence): SiteEnvironment {
                    $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
                    if ($current->site_id !== $demo->site_id || $current->worker_connection_id !== $demo->worker_connection_id
                        || $current->worker_site_slug !== $demo->slug
                        || (! $current->worker_deletion_pending && ! in_array($current->worker_action_pending, ['demo:'.$demo->id, $fence], true))) {
                        throw new RuntimeException('The demo cleanup fence changed.');
                    }
                    if (! $current->worker_deletion_pending && $current->worker_action_pending !== $fence) {
                        $current->update(['worker_action_pending' => $fence, 'status_revision' => $current->status_revision + 1]);
                    }

                    return $current;
                });
                if (! $environment->worker_deletion_pending) {
                    app(EnvironmentDeletionCleanup::class)->prepareWorkerDeletion($environment->id, $fence, true);
                }
                if ($remote !== null) {
                    $worker->releaseManagedIngress($demo->slug, $hostname);
                    $worker->deleteSite($demo->slug, $demo->slug);
                }
                DB::transaction(function () use ($demo, $environment): void {
                    $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
                    $site = Site::lockForUpdate()->findOrFail($demo->site_id);
                    if (! $current->worker_deletion_pending || $current->worker_site_slug !== $demo->slug
                        || $current->worker_connection_id !== $demo->worker_connection_id
                        || CloudflareRoute::where('site_environment_id', $current->id)->exists()
                        || CloudflareHostname::where('site_environment_id', $current->id)->exists()) {
                        throw new RuntimeException('Demo cleanup could not confirm the final reservation.');
                    }
                    DemoCredential::whereKey($demo->id)->delete();
                    $current->deleteOrFail();
                    $site->deleteOrFail();
                    DemoRequest::whereKey($demo->id)->update([
                        'backup_id' => null, 'phase' => 'cleaned',
                        'state' => $demo->state === 'ready' ? 'expired' : $demo->state,
                    ]);
                });

                return true;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('The demo request is already being processed.', previous: $exception);
        }
    }
}
