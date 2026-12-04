<?php

namespace MM\Aeris\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Jobs\RunSiteRecovery;
use MM\Aeris\Models\CloudflareHostname;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteAddressClaim;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\SiteSshCredential;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Throwable;

class SiteRecoveries
{
    /**
     * Pause failed monitoring attempts without deleting data or releasing reservations.
     *
     * @param  SiteRecovery  $recovery  The authorized operation reporting a retryable failure.
     * @return void
     */
    public function pause(SiteRecovery $recovery): void
    {
        try {
            Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery): void {
                DB::transaction(function () use ($recovery): void {
                    $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                    abort_unless(in_array($current->state, ['queued', 'running'], true) && $current->error !== null, 409);
                    $current->update(['state' => 'unknown', 'error' => Copy::text('sites.recovery-status.retries-paused')]);
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-recoveries.this-operation-is-still-being-processed-stop-f2ace22'), previous: $exception);
        }
    }

    /**
     * Release an inspected failure only after confirming stable original placements.
     *
     * @param  SiteRecovery  $recovery  Portal-authorized failed or uncertain operation.
     * @return void
     */
    public function release(SiteRecovery $recovery): void
    {
        try {
            Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery): void {
                DB::transaction(function () use ($recovery): void {
                    $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                    abort_unless(in_array($current->state, ['failed', 'unknown'], true), 409);
                    $destination = AerisWorker::forConnection(WorkerConnection::findOrFail($current->destination_worker_id));
                    $destination->checkRecoverySupport();
                    foreach ($current->environments as $entry) {
                        $operation = $destination->inspectRestore($entry['slug'], $entry['restore_id']);
                        abort_if($operation && in_array($operation['state'], ['queued', 'running'], true), 409, Copy::text('messages.guards.a-worker-restore-is-still-active-39dba43'));
                    }
                    if ($current->kind === 'migration') {
                        if (($current->routing['local_cleanup_complete'] ?? false)
                            || (isset($current->routing['address_mode']) && $current->routing['complete'])
                            || CloudflareHostname::whereIn('site_environment_id', array_column($current->environments, 'environment_id'))
                                ->where('state', '!=', 'recorded')->exists()
                            || CloudflareRoute::whereIn('site_environment_id', array_column($current->environments, 'environment_id'))
                                ->whereNotIn('id', array_column($current->routing['routes'], 'id'))->exists()) {
                            throw new RuntimeException(Copy::text('sites.recovery-status.cutover-release-blocked'));
                        }
                        app(CloudflareRouting::class)->assertSourceRoutes($current->routing['routes']);
                    }
                    $site = Site::lockForUpdate()->findOrFail($current->site_id);
                    foreach ($site->environments()->lockForUpdate()->get() as $environment) {
                        abort_unless($environment->worker_action_pending === 'recovery:'.$current->id, 409);
                        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($environment->worker_connection_id));
                        try {
                            $result = $worker->getSite($environment->worker_site_slug);
                        } catch (RuntimeException $exception) {
                            if ($exception->getCode() !== 404 || $environment->worker_claim_confirmed) {
                                throw $exception;
                            }
                            $environment->deleteOrFail();

                            continue;
                        }
                        if (! in_array($result['status'], ['ready', 'stopped', 'failed'], true)
                            || ($environment->worker_claim_confirmed && ($environment->url !== $result['url'] || $environment->port !== $result['port']))
                            || (! $environment->worker_claim_confirmed && (($result['theme_slug'] ?? null) !== $site->slug
                                || ($result['environment'] ?? null) !== $environment->name
                                || ($result['source_site_slug'] ?? null) !== $site->rootEnvironment->worker_site_slug))) {
                            throw new RuntimeException(Copy::text('messages.site-recoveries.a-worker-placement-or-outcome-is-not-c6a88f8'));
                        }
                        $environment->update(['worker_claim_confirmed' => true, 'worker_action_pending' => null,
                            'status' => $result['status'], 'url' => $result['url'], 'port' => $result['port'],
                            'pending_url' => null, 'error' => $result['error'], 'status_revision' => $environment->status_revision + 1]);
                        if ($current->kind === 'migration') {
                            $entry = collect($current->environments)->firstWhere('environment_id', $environment->id);
                            $planned = $entry['create']['public_url'] ?? null;
                            if ($planned !== null && $planned !== $entry['url']
                                && ! collect($current->routing['routes'])->contains(fn ($route) => 'https://'.$route['hostname'] === $planned)) {
                                SiteAddressClaim::where('site_environment_id', $environment->id)->where('hostname', parse_url($planned, PHP_URL_HOST))->delete();
                            }
                        }
                    }
                    $current->update(['state' => 'cancelled', 'phase' => 'cancelled', 'finished_at' => now(),
                        'error' => Copy::text('messages.site-recoveries.released-after-operator-inspection-no-restore-or-0f637e1')]);
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-recoveries.this-operation-is-still-being-processed-stop-f2ace22'), previous: $exception);
        }
    }

    /**
     * Restore a saved backup only into an existing environment of its source site.
     *
     * @param  Site  $site  Authorized source site.
     * @param  SiteBackup  $backup  Authorized completed snapshot.
     * @param  string  $destination  Existing destination environment name.
     * @return SiteRecovery Durable overwrite with a mandatory safety snapshot.
     */
    public function restore(Site $site, SiteBackup $backup, string $destination): SiteRecovery
    {
        try {
            return Cache::lock('site-backup:'.$backup->id, 1100)->block(5, function () use ($site, $backup, $destination): SiteRecovery {
                $backup = $backup->fresh();
                abort_unless($backup && $backup->site_id === $site->id && $backup->organization_id === $site->organization_id, 404);
                abort_unless($backup->state === 'ready', 409, Copy::text('messages.guards.choose-a-completed-backup-4623316'));
                $stream = app(SiteBackups::class)->openVerified($backup);
                fclose($stream);

                return $this->reserve($site, 'restore', $destination, backupId: $backup->id);
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-recoveries.this-backup-is-already-in-use-please-4ed637f'), previous: $exception);
        }
    }

    /**
     * Clone a whole environment into an existing or unused slot on the same site.
     *
     * @param  Site  $site  Authorized source site.
     * @param  string  $source  Running source environment name.
     * @param  string  $destination  Different destination environment name.
     * @return SiteRecovery Durable clone with safety backup for existing destinations.
     */
    public function clone(Site $site, string $source, string $destination): SiteRecovery
    {
        abort_if($source === $destination, 422, Copy::text('messages.guards.choose-a-different-destination-environment-2cca704'));

        return $this->reserve($site, 'clone', $destination, source: $source);
    }

    /**
     * Move the complete environment collection without deleting its original data.
     *
     * @param  Site  $site  Portal-authorized site.
     * @param  int  $workerId  Different destination worker.
     * @param  bool  $addressChanges  Explicit approval to follow a different addressing mode.
     * @param  string|null  $addressPlan  Fingerprint of the addresses shown to the operator.
     * @return SiteRecovery Durable coordinated migration.
     */
    public function migrate(Site $site, int $workerId, bool $addressChanges = false, ?string $addressPlan = null): SiteRecovery
    {
        return $this->reserve($site, 'migration', workerId: $workerId, addressChanges: $addressChanges, addressPlan: $addressPlan);
    }

    /**
     * Preview destination addresses without creating tunnels or changing provider resources.
     *
     * @param  Site  $site  Authorized source collection.
     * @param  int  $workerId  Registered destination worker.
     * @param  array<int, array<string, mixed>>|null  $routes  Already locked source routes, when reserving.
     * @return array{mode: string, changes: bool, urls: array<int, string|null>, fingerprint: string} Planned public URLs; null means destination localhost.
     */
    public function migrationPlan(Site $site, int $workerId, ?array $routes = null): array
    {
        $public = app(CloudflareApi::class)->workerDomains($workerId);
        $environments = $site->environments->sortBy('id')->values();
        $routes ??= CloudflareRoute::whereIn('site_environment_id', $environments->modelKeys())->get()->toArray();
        $urls = [];
        $changes = false;
        foreach ($environments as $environment) {
            $owned = collect($routes)->where('site_environment_id', $environment->id);
            $vanity = $owned->firstWhere('kind', 'site');
            $url = null;
            if ($public) {
                $url = $vanity === null
                    ? app(CloudflareRouting::class)->siteUrl($site->slug, $environment->name, $workerId)
                    : ($owned->contains(fn ($route) => 'https://'.$route['hostname'] === $environment->url)
                        ? $environment->url : 'https://'.$vanity['hostname']);
            }
            $urls[$environment->id] = $url;
            $changes = $changes || ($url === null ? str_starts_with($environment->url ?? '', 'https://') : $url !== $environment->url);
        }

        $mode = $public ? 'cloudflare' : 'local';

        return ['mode' => $mode, 'changes' => $changes, 'urls' => $urls,
            'fingerprint' => hash('sha256', json_encode([$site->id, $workerId, $mode, $urls,
                $environments->map(fn ($environment) => $environment->only(['id', 'worker_connection_id', 'url']))->all()], JSON_THROW_ON_ERROR))];
    }

    /**
     * Fence the whole collection before any snapshot, upload or worker mutation.
     *
     * @param  Site  $site  Authorized site.
     * @param  string  $kind  Restore, clone or migration.
     * @param  string|null  $destination  Selected same-site slot.
     * @param  string|null  $backupId  Completed input backup.
     * @param  string|null  $source  Clone source slot.
     * @param  int|null  $workerId  Migration destination.
     * @param  bool  $addressChanges  Explicit approval for the planned address conversion.
     * @param  string|null  $addressPlan  Fingerprint of the approved address preview.
     * @return SiteRecovery Durable reservation.
     */
    private function reserve(Site $site, string $kind, ?string $destination = null, ?string $backupId = null, ?string $source = null, ?int $workerId = null, bool $addressChanges = false, ?string $addressPlan = null): SiteRecovery
    {
        $queue = config('queue.default');
        if (! in_array(config('queue.connections.'.$queue.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$queue.'.retry_after') <= 1050) {
            throw new RuntimeException(Copy::text('messages.site-recoveries.configure-a-database-or-redis-queue-with-fc1f619'));
        }
        try {
            return Cache::lock('site-automation:'.$site->id, 240)->block(5, function () use ($site, $kind, $destination, $backupId, $source, $workerId, $addressChanges, $addressPlan): SiteRecovery {
                return DB::transaction(function () use ($site, $kind, $destination, $backupId, $source, $workerId, $addressChanges, $addressPlan): SiteRecovery {
                    $current = Site::lockForUpdate()->findOrFail($site->id);
                    abort_unless($current->organization_id === $site->organization_id, 409);
                    $operations = app(SiteEnvironmentOperations::class);
                    $operations->assertSyncIdle($current);
                    $environments = $current->environments()->orderBy('id')->lockForUpdate()->get();
                    abort_if($environments->isEmpty(), 409, Copy::text('messages.guards.this-site-has-no-environments-4907c74'));
                    foreach ($environments as $environment) {
                        $operations->assertIdle($environment);
                        $operations->workerFor($environment);
                    }
                    $root = $environments->first();
                    abort_unless($root, 409, Copy::text('messages.guards.this-site-needs-a-confirmed-original-environment-e51d9d1'));
                    $workerId ??= $root->worker_connection_id;
                    WorkerConnection::lockForUpdate()->findOrFail($workerId);
                    $routes = [];
                    $plan = null;
                    if ($kind === 'migration') {
                        abort_if($workerId === $root->worker_connection_id, 422, Copy::text('messages.guards.choose-a-different-worker-3581ffb'));
                        if ($current->organization_id !== null) {
                            abort_unless($current->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                        }
                        $targets = $environments->sortBy(fn ($environment) => $environment->id === $root->id ? -1 : $environment->id);
                        $routes = CloudflareRoute::with('deployment')->whereIn('site_environment_id', $targets->modelKeys())->lockForUpdate()->get();
                        if (CloudflareHostname::whereIn('site_environment_id', $targets->modelKeys())
                            ->where(fn ($query) => $query->where('state', '!=', 'recorded')->orWhereNull('remote_id'))->exists()) {
                            throw new RuntimeException(Copy::text('sites.recovery-status.hostname-unsettled'));
                        }
                        foreach ($routes as $route) {
                            abort_unless(in_array($route->kind, ['site', 'custom'], true) && $route->state === 'configured'
                                && $route->deployment?->worker_connection_id === $root->worker_connection_id, 409,
                                Copy::text('messages.guards.resolve-routing-changes-and-remove-ssh-routes-549190d'));
                        }
                        $routes = $routes->map(fn ($route) => $route->only(['id', 'site_environment_id', 'cloudflare_deployment_id',
                            'kind', 'hostname', 'origin', 'origin_request', 'dns_id']))->all();
                        $current->setRelation('environments', $environments);
                        $plan = $this->migrationPlan($current, $workerId, $routes);
                        if ($plan['changes'] && (! $addressChanges || $addressPlan === null || ! hash_equals($plan['fingerprint'], $addressPlan))) {
                            throw ValidationException::withMessages(['address_changes' => Copy::text('sites.recovery-status.address-change-confirmation-required')]);
                        }
                    } else {
                        abort_unless(in_array($destination, ['development', 'staging', 'production'], true), 422);
                        $target = $environments->firstWhere('name', $destination);
                        if ($target === null) {
                            abort_unless($kind === 'clone' && $environments->count() < 3, 409, Copy::text('messages.guards.choose-an-existing-destination-9c4ad01'));
                            $target = $current->environments()->create([
                                'name' => $destination, 'worker_connection_id' => $root->worker_connection_id,
                                'worker_site_slug' => substr($current->slug, 0, 25).'-'.match ($destination) {
                                    'development' => 'dev', 'staging' => 'stage', 'production' => 'prod'
                                }.'-'.Str::lower(Str::random(6)),
                                'status' => 'provisioning', 'worker_claim_confirmed' => false,
                            ]);
                        }
                        $targets = collect([$target]);
                    }
                    $cloneSource = $source === null ? null : $environments->firstWhere('name', $source);
                    abort_if($source !== null && (! $cloneSource || $cloneSource->status !== 'ready'), 409, Copy::text('messages.guards.start-the-source-environment-first-15b814a'));
                    $operations->assertThemeEditingClosed($current);
                    $entries = [];
                    foreach ($targets as $target) {
                        $create = $kind === 'migration' || ! $target->worker_claim_confirmed;
                        abort_unless($create && $kind === 'clone' || $target->status === 'ready', 409, Copy::text('messages.guards.start-the-destination-environments-first-7906d05'));
                        $payload = null;
                        if ($create) {
                            $payload = ['theme_slug' => $current->slug, 'environment' => $target->name,
                                'title' => $target->title ?: $current->title, 'managed_ingress' => false];
                            if ($kind === 'migration' && $plan['mode'] === 'cloudflare') {
                                $vanity = collect($routes)->first(fn ($route) => $route['site_environment_id'] === $target->id && $route['kind'] === 'site');
                                $payload['managed_ingress'] = true;
                                $payload['managed_ingress_hostname'] = $vanity['hostname'] ?? parse_url($plan['urls'][$target->id], PHP_URL_HOST);
                            }
                            if ($target->id !== $root->id) {
                                $payload['source_site_slug'] = $root->worker_site_slug;
                            }
                            $url = $kind === 'migration' ? $plan['urls'][$target->id]
                                : app(CloudflareRouting::class)->siteUrl($current->slug, $target->name, $workerId);
                            if ($url !== null && str_starts_with($url, 'https://')) {
                                $payload['public_url'] = $url;
                                if ($kind === 'clone') {
                                    $payload['managed_ingress'] = true;
                                }
                                $operations->reserveAddress($target, $url);
                                $target->update(['pending_url' => $url]);
                            }
                        }
                        $entries[] = [
                            'environment_id' => $target->id, 'name' => $target->name, 'slug' => $target->worker_site_slug,
                            'worker_id' => $target->worker_connection_id, 'url' => $target->url, 'port' => $target->port,
                            'source_environment_id' => $kind === 'migration' ? $target->id : $cloneSource?->id,
                            'backup_id' => $backupId, 'safety_backup_id' => null, 'restore_id' => (string) Str::uuid(),
                            'create' => $payload, 'uploaded' => false, 'result' => null, 'cleaned' => false,
                        ];
                    }
                    $recovery = SiteRecovery::create(['site_id' => $current->id, 'kind' => $kind, 'destination_worker_id' => $workerId,
                        'environments' => $entries, 'routing' => ['routes' => $routes, 'complete' => false, 'manual' => false,
                            'address_mode' => $plan['mode'] ?? null]]);
                    $current->environments()->update(['worker_action_pending' => 'recovery:'.$recovery->id,
                        'status_revision' => DB::raw('status_revision + 1')]);
                    DB::afterCommit(function () use ($recovery): void {
                        try {
                            RunSiteRecovery::dispatch($recovery->id);
                        } catch (Throwable $exception) {
                            report($exception);
                            $recovery->update(['state' => 'unknown', 'error' => Copy::text('messages.site-recoveries.the-request-could-not-be-queued-contact-e270456')]);
                        }
                    });

                    return $recovery;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-recoveries.another-site-operation-is-running-please-retry-c898053'), previous: $exception);
        }
    }

    /**
     * Advance a recovery without combining multiple long transfers in one queue attempt.
     *
     * @param  SiteRecovery  $recovery  Durable approved operation.
     * @return SiteRecovery Current progress.
     */
    public function reconcile(SiteRecovery $recovery): SiteRecovery
    {
        try {
            return Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery): SiteRecovery {
                $recovery = $recovery->fresh();
                if (! in_array($recovery->state, ['queued', 'running'], true)) {
                    return $recovery;
                }
                $site = Site::findOrFail($recovery->site_id);
                $entries = $recovery->environments;
                if ($recovery->kind === 'migration' && isset($recovery->routing['address_mode'])
                    && $recovery->routing['address_mode'] !== (app(CloudflareApi::class)->workerDomains($recovery->destination_worker_id) ? 'cloudflare' : 'local')) {
                    throw new RuntimeException(Copy::text('workers.routing.errors.policy-changed'));
                }
                foreach ($site->environments as $environment) {
                    abort_unless($environment->worker_action_pending === 'recovery:'.$recovery->id && ! $environment->worker_deletion_pending, 409);
                }
                foreach ($entries as $entry) {
                    $environment = $site->environments->firstWhere('id', $entry['environment_id']);
                    abort_unless($environment && $environment->worker_connection_id === $entry['worker_id']
                        && $environment->worker_site_slug === $entry['slug'] && $environment->url === $entry['url'] && $environment->port === $entry['port'], 409);
                }
                if ($recovery->state === 'queued') {
                    $destinationWorker = AerisWorker::forConnection(WorkerConnection::findOrFail($recovery->destination_worker_id));
                    $destinationWorker->checkRecoverySupport();
                    if ($recovery->kind === 'migration') {
                        AerisWorker::forConnection(WorkerConnection::findOrFail($entries[0]['worker_id']))->checkRecoverySupport(true);
                        $occupied = collect($destinationWorker->sites())->pluck('slug');
                        if ($occupied->intersect(array_column($entries, 'slug'))->isNotEmpty()) {
                            throw new RuntimeException(Copy::text('messages.site-recoveries.the-destination-already-contains-a-matching-site-e089e85'));
                        }
                    }
                    if ($recovery->kind === 'migration' && ($recovery->routing['address_mode'] ?? null) === 'local') {
                        app(CloudflareRouting::class)->assertSourceRoutes($recovery->routing['routes']);
                    } elseif ($recovery->routing['routes'] !== []) {
                        app(CloudflareRouting::class)->prepareSiteMoveRoutes($recovery->routing['routes'], $recovery->destination_worker_id);
                    } elseif (collect($entries)->contains(fn ($entry) => $entry['create']['managed_ingress'] ?? false)) {
                        app(CloudflareRouting::class)->ensureWorkerTunnel($recovery->destination_worker_id);
                    }
                    $recovery->update(['state' => 'running', 'phase' => 'backing_up']);

                    return $recovery->fresh();
                }
                $backups = app(SiteBackups::class);
                foreach ($entries as $index => &$entry) {
                    $sourceId = $entry['source_environment_id'];
                    foreach (['backup_id', 'safety_backup_id'] as $field) {
                        if ($field === 'backup_id' && $sourceId === null || $field === 'safety_backup_id'
                            && ($recovery->kind === 'migration' || $entry['create'] !== null)) {
                            continue;
                        }
                        $environmentId = $field === 'backup_id' ? $sourceId : $entry['environment_id'];
                        if ($entry[$field] === null) {
                            DB::transaction(function () use ($recovery, &$entries, $index, $field, $environmentId, $backups): void {
                                $environment = SiteEnvironment::lockForUpdate()->findOrFail($environmentId);
                                $backup = $backups->reserveForRecovery($environment, $recovery, $recovery->kind === 'migration');
                                $entries[$index][$field] = $backup->id;
                                $recovery->update(['environments' => $entries, 'phase' => 'backing_up']);
                            });

                            return $recovery->fresh();
                        }
                        $backup = SiteBackup::findOrFail($entry[$field]);
                        if ($backup->state !== 'ready') {
                            if (in_array($backup->state, ['failed', 'unknown'], true)) {
                                $recovery->update(['state' => 'failed', 'phase' => 'failed', 'error' => Copy::text('messages.site-recoveries.a-backup-could-not-be-completed-no-be2bb52')]);
                            } else {
                                $backups->reconcile($backup);
                            }

                            return $recovery->fresh();
                        }
                    }
                }
                unset($entry);
                $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($recovery->destination_worker_id));
                foreach ($entries as $index => &$entry) {
                    $backup = SiteBackup::findOrFail($entry['backup_id']);
                    if (! $entry['uploaded']) {
                        $stream = $backups->openVerified($backup);
                        try {
                            $worker->uploadRestore($entry['restore_id'], $stream, $backup->size, $backup->sha256);
                        } finally {
                            if (is_resource($stream)) {
                                fclose($stream);
                            }
                        }
                        $entry['uploaded'] = true;
                        $recovery->update(['environments' => $entries, 'phase' => 'uploading']);

                        return $recovery->fresh();
                    }
                    if ($entry['result'] === null) {
                        $status = $worker->restoreStatus($entry['slug'], $entry['restore_id'], $backup->size, $backup->sha256, $entry['create']);
                        $recovery->update(['phase' => 'restoring']);
                        if ($status['state'] === 'failed') {
                            $recovery->update(['state' => 'failed', 'phase' => 'failed',
                                'error' => Copy::text('messages.site-recoveries.restoration-failed-safety-backups-and-reservations-have-cc8c44b')]);
                        } elseif ($status['state'] === 'succeeded') {
                            $result = $worker->getSite($entry['slug']);
                            if ($result['status'] !== 'ready' || ($entry['create'] === null && ($result['port'] !== $entry['port'] || $result['url'] !== $entry['url']))
                                || ($entry['create'] !== null && (($result['theme_slug'] ?? null) !== $site->slug
                                    || ($result['environment'] ?? null) !== $entry['name']
                                    || (isset($entry['create']['source_site_slug']) && ($result['source_site_slug'] ?? null) !== $entry['create']['source_site_slug'])
                                    || (isset($entry['create']['public_url']) && $result['url'] !== $entry['create']['public_url'])))) {
                                throw new RuntimeException(Copy::text('messages.site-recoveries.the-restored-environment-does-not-match-its-f00a258'));
                            }
                            $entry['result'] = $result;
                            $recovery->update(['environments' => $entries]);
                        }

                        return $recovery->fresh();
                    }
                    if (! $entry['cleaned']) {
                        $worker->deleteRestoreUpload($entry['restore_id']);
                        $entry['cleaned'] = true;
                        $recovery->update(['environments' => $entries]);

                        return $recovery->fresh();
                    }
                }
                unset($entry);
                foreach ($entries as $entry) {
                    $current = $worker->getSite($entry['slug']);
                    if ($current['status'] !== 'ready' || $current['url'] !== $entry['result']['url'] || $current['port'] !== $entry['result']['port']) {
                        throw new RuntimeException(Copy::text('messages.site-recoveries.a-restored-environment-changed-before-completion-inspect-774c689'));
                    }
                }
                if ($recovery->kind === 'migration') {
                    foreach ($entries as $entry) {
                        $original = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['worker_id']))->getSite($entry['slug']);
                        if ($original['status'] !== 'stopped' || $original['url'] !== $entry['url'] || $original['port'] !== $entry['port']) {
                            throw new RuntimeException(Copy::text('messages.site-recoveries.the-source-environment-is-no-longer-paused-5ddc55f'));
                        }
                    }
                    if (! $recovery->routing['complete']) {
                        if (($recovery->routing['address_mode'] ?? null) === 'local') {
                            app(EnvironmentDeletionCleanup::class)->removeForMigration($recovery);
                            $recovery->refresh();
                        } else {
                            app(CloudflareRouting::class)->moveSiteRoutes($recovery->routing['routes'], $recovery->destination_worker_id,
                                collect($entries)->mapWithKeys(fn ($entry) => [$entry['environment_id'] => $entry['result']['port']])->all());
                            foreach ($entries as $entry) {
                                if (($entry['create']['managed_ingress'] ?? false)
                                    && ! collect($recovery->routing['routes'])->contains(fn ($route) => $route['site_environment_id'] === $entry['environment_id'] && $route['kind'] === 'site')) {
                                    $environment = SiteEnvironment::findOrFail($entry['environment_id']);
                                    $environment->forceFill(['worker_connection_id' => $recovery->destination_worker_id,
                                        'worker_claim_confirmed' => true, 'status' => 'ready',
                                        'url' => $entry['result']['url'], 'port' => $entry['result']['port']]);
                                    app(CloudflareRouting::class)->publishSite($environment);
                                }
                            }
                        }
                        $routing = $recovery->routing;
                        $routing['complete'] = true;
                        $recovery->update(['routing' => $routing, 'phase' => 'routing']);

                        return $recovery->fresh();
                    }
                    if ($recovery->routing['manual'] && ! $recovery->manual_routing_confirmed) {
                        $recovery->update(['phase' => 'awaiting_routing']);

                        return $recovery->fresh();
                    }
                }
                if ($recovery->kind === 'clone' && ($entries[0]['create']['managed_ingress'] ?? false) && ! $recovery->routing['complete']) {
                    $environment = SiteEnvironment::findOrFail($entries[0]['environment_id']);
                    $environment->forceFill(['worker_claim_confirmed' => true, 'worker_action_pending' => null,
                        'url' => $entries[0]['result']['url'], 'port' => $entries[0]['result']['port'], 'status' => 'ready']);
                    app(CloudflareRouting::class)->publishSite($environment);
                    $routing = $recovery->routing;
                    $routing['complete'] = true;
                    $recovery->update(['routing' => $routing, 'phase' => 'routing']);

                    return $recovery->fresh();
                }
                $this->finish($recovery);

                return $recovery->fresh();
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-recoveries.this-operation-is-already-being-processed-e9c7349'), previous: $exception);
        }
    }

    /**
     * Commit all destination placements together after confirmed restoration and routing.
     *
     * @param  SiteRecovery  $recovery  Completed worker operations.
     * @return void
     */
    private function finish(SiteRecovery $recovery): void
    {
        DB::transaction(function () use ($recovery): void {
            $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
            $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
            abort_unless($current->state === 'running', 409);
            WorkerConnection::lockForUpdate()->findOrFail($recovery->destination_worker_id);
            if ($recovery->kind === 'migration' && isset($current->routing['address_mode'])
                && $current->routing['address_mode'] !== (app(CloudflareApi::class)->workerDomains($recovery->destination_worker_id) ? 'cloudflare' : 'local')) {
                throw new RuntimeException(Copy::text('workers.routing.errors.policy-changed'));
            }
            foreach ($recovery->environments as $entry) {
                $environment = $site->environments()->lockForUpdate()->findOrFail($entry['environment_id']);
                abort_unless($environment->worker_action_pending === 'recovery:'.$recovery->id, 409);
                $environment->update(['worker_connection_id' => $recovery->destination_worker_id,
                    'worker_claim_confirmed' => true, 'status' => 'ready', 'title' => $entry['result']['title'],
                    'url' => $entry['result']['url'], 'port' => $entry['result']['port'], 'pending_url' => null,
                    'error' => null, 'status_checked_at' => now(), 'status_check_error' => null]);
            }
            if ($recovery->kind === 'migration') {
                SiteSshCredential::whereIn('site_environment_id', collect($recovery->environments)->pluck('environment_id'))->delete();
                if (($recovery->routing['address_mode'] ?? null) === 'local') {
                    SiteAddressClaim::whereIn('site_environment_id', collect($recovery->environments)->pluck('environment_id'))->delete();
                    $site->organization_domain_id = null;
                }
            }
            $site->environments()->where('worker_action_pending', 'recovery:'.$recovery->id)
                ->update(['worker_action_pending' => null, 'status_revision' => DB::raw('status_revision + 1')]);
            $site->forceFill(['sync_applied_at' => null, 'sync_error' => null])->saveOrFail();
            $current->update(['state' => 'ready', 'phase' => 'complete', 'finished_at' => now(), 'error' => null]);
        });
    }
}
