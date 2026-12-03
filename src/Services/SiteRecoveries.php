<?php

namespace MM\Aeris\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Jobs\RunSiteRecovery;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\SiteSshCredential;
use MM\Aeris\Models\WorkerConnection;
use RuntimeException;
use Throwable;

class SiteRecoveries
{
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
                        abort_if($operation && in_array($operation['state'], ['queued', 'running'], true), 409, 'A worker restore is still active.');
                    }
                    if ($current->kind === 'migration') {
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
                                || ($result['source_site_slug'] ?? null) !== $site->developmentEnvironment->worker_site_slug))) {
                            throw new RuntimeException('A worker placement or outcome is not settled. The site remains fenced.');
                        }
                        $environment->update(['worker_claim_confirmed' => true, 'worker_action_pending' => null,
                            'status' => $result['status'], 'url' => $result['url'], 'port' => $result['port'],
                            'pending_url' => null, 'error' => $result['error'], 'status_revision' => $environment->status_revision + 1]);
                    }
                    $current->update(['state' => 'cancelled', 'phase' => 'cancelled', 'finished_at' => now(),
                        'error' => 'Released after operator inspection. No restore or worker deletion was repeated.']);
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('This operation is still being processed. Stop and inspect it before releasing.', previous: $exception);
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
                abort_unless($backup->state === 'ready', 409, 'Choose a completed backup.');
                $stream = app(SiteBackups::class)->openVerified($backup);
                fclose($stream);

                return $this->reserve($site, 'restore', $destination, backupId: $backup->id);
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('This backup is already in use. Please retry.', previous: $exception);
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
        abort_if($source === $destination, 422, 'Choose a different destination environment.');

        return $this->reserve($site, 'clone', $destination, source: $source);
    }

    /**
     * Move the complete environment collection without deleting its original data.
     *
     * @param  Site  $site  Portal-authorized site.
     * @param  int  $workerId  Different destination worker.
     * @return SiteRecovery Durable coordinated migration.
     */
    public function migrate(Site $site, int $workerId): SiteRecovery
    {
        return $this->reserve($site, 'migration', workerId: $workerId);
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
     * @return SiteRecovery Durable reservation.
     */
    private function reserve(Site $site, string $kind, ?string $destination = null, ?string $backupId = null, ?string $source = null, ?int $workerId = null): SiteRecovery
    {
        $queue = config('queue.default');
        if (! in_array(config('queue.connections.'.$queue.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$queue.'.retry_after') <= 1050) {
            throw new RuntimeException('Configure a database or Redis queue with retry_after above 1050 seconds before restoring.');
        }
        try {
            return Cache::lock('site-automation:'.$site->id, 240)->block(5, function () use ($site, $kind, $destination, $backupId, $source, $workerId): SiteRecovery {
                return DB::transaction(function () use ($site, $kind, $destination, $backupId, $source, $workerId): SiteRecovery {
                    $current = Site::lockForUpdate()->findOrFail($site->id);
                    abort_unless($current->organization_id === $site->organization_id, 409);
                    $operations = app(SiteEnvironmentOperations::class);
                    $operations->assertSyncIdle($current);
                    $environments = $current->environments()->orderBy('id')->lockForUpdate()->get();
                    abort_if($environments->isEmpty(), 409, 'This site has no environments.');
                    foreach ($environments as $environment) {
                        $operations->assertIdle($environment);
                        $operations->workerFor($environment);
                    }
                    $root = $environments->firstWhere('name', 'development');
                    abort_unless($root, 409, 'This site needs a confirmed development environment.');
                    $workerId ??= $root->worker_connection_id;
                    WorkerConnection::lockForUpdate()->findOrFail($workerId);
                    $routes = [];
                    if ($kind === 'migration') {
                        abort_if($workerId === $root->worker_connection_id, 422, 'Choose a different worker.');
                        if ($current->organization_id !== null) {
                            abort_unless($current->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                        }
                        $targets = $environments->sortBy(fn ($environment) => array_search($environment->name, ['development', 'staging', 'production'], true));
                        $routes = CloudflareRoute::with('deployment')->whereIn('site_environment_id', $targets->modelKeys())->lockForUpdate()->get();
                        foreach ($routes as $route) {
                            abort_unless(in_array($route->kind, ['site', 'custom'], true) && $route->state === 'configured'
                                && $route->deployment?->worker_connection_id === $root->worker_connection_id, 409,
                                'Resolve routing changes and remove SSH routes before moving this site.');
                        }
                        $routes = $routes->map(fn ($route) => $route->only(['id', 'site_environment_id', 'cloudflare_deployment_id',
                            'kind', 'hostname', 'origin', 'origin_request', 'dns_id']))->all();
                    } else {
                        abort_unless(in_array($destination, ['development', 'staging', 'production'], true), 422);
                        $target = $environments->firstWhere('name', $destination);
                        if ($target === null) {
                            abort_unless($kind === 'clone' && $environments->count() < 3, 409, 'Choose an existing destination.');
                            $target = $current->environments()->create([
                                'name' => $destination, 'worker_connection_id' => $root->worker_connection_id,
                                'worker_site_slug' => substr($current->slug, 0, 25).'-'.($destination === 'staging' ? 'stage' : 'prod').'-'.Str::lower(Str::random(6)),
                                'status' => 'provisioning', 'worker_claim_confirmed' => false,
                            ]);
                        }
                        $targets = collect([$target]);
                    }
                    $cloneSource = $source === null ? null : $environments->firstWhere('name', $source);
                    abort_if($source !== null && (! $cloneSource || $cloneSource->status !== 'ready'), 409, 'Start the source environment first.');
                    $entries = [];
                    foreach ($targets as $target) {
                        $create = $kind === 'migration' || ! $target->worker_claim_confirmed;
                        abort_unless($create && $kind === 'clone' || $target->status === 'ready', 409, 'Start the destination environments first.');
                        $payload = null;
                        if ($create) {
                            $payload = ['theme_slug' => $current->slug, 'environment' => $target->name,
                                'title' => $target->title ?: $current->title, 'managed_ingress' => false];
                            if ($kind === 'migration') {
                                $vanity = collect($routes)->first(fn ($route) => $route['site_environment_id'] === $target->id && $route['kind'] === 'site');
                                if ($vanity !== null) {
                                    $payload['managed_ingress'] = true;
                                    $payload['managed_ingress_hostname'] = $vanity['hostname'];
                                }
                            }
                            if ($target->name !== 'development') {
                                $payload['source_site_slug'] = $root->worker_site_slug;
                            }
                            $url = $kind === 'migration' ? $target->url
                                : app(CloudflareRouting::class)->siteUrl($current->slug, $target->name, $workerId);
                            if ($url !== null && str_starts_with($url, 'https://')) {
                                $payload['public_url'] = $url;
                                if ($kind === 'clone') {
                                    $payload['managed_ingress'] = true;
                                    $operations->reserveAddress($target, $url);
                                    $target->update(['pending_url' => $url]);
                                }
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
                    $manual = $kind === 'migration' && $targets->contains(fn ($target) => str_starts_with($target->url, 'https://')
                        && ! collect($routes)->contains(fn ($route) => $route['site_environment_id'] === $target->id && 'https://'.$route['hostname'] === $target->url));
                    $recovery = SiteRecovery::create(['site_id' => $current->id, 'kind' => $kind, 'destination_worker_id' => $workerId,
                        'environments' => $entries, 'routing' => ['routes' => $routes, 'complete' => false, 'manual' => $manual]]);
                    $current->environments()->update(['worker_action_pending' => 'recovery:'.$recovery->id,
                        'status_revision' => DB::raw('status_revision + 1')]);
                    DB::afterCommit(function () use ($recovery): void {
                        try {
                            RunSiteRecovery::dispatch($recovery->id);
                        } catch (Throwable $exception) {
                            report($exception);
                            $recovery->update(['state' => 'unknown', 'error' => 'The request could not be queued. Contact a portal administrator before trying again.']);
                        }
                    });

                    return $recovery;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('Another site operation is running. Please retry.', previous: $exception);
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
                            throw new RuntimeException('The destination already contains a matching site identifier. No source has been paused.');
                        }
                    }
                    if ($recovery->routing['routes'] !== []) {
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
                                $recovery->update(['state' => 'failed', 'phase' => 'failed', 'error' => 'A backup could not be completed. No restore was started. Contact a portal administrator.']);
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
                                'error' => 'Restoration failed. Safety backups and reservations have been kept. Contact a portal administrator.']);
                        } elseif ($status['state'] === 'succeeded') {
                            $result = $worker->getSite($entry['slug']);
                            if ($result['status'] !== 'ready' || ($entry['create'] === null && ($result['port'] !== $entry['port'] || $result['url'] !== $entry['url']))
                                || ($entry['create'] !== null && (($result['theme_slug'] ?? null) !== $site->slug
                                    || ($result['environment'] ?? null) !== $entry['name']
                                    || (isset($entry['create']['source_site_slug']) && ($result['source_site_slug'] ?? null) !== $entry['create']['source_site_slug'])
                                    || (isset($entry['create']['public_url']) && $result['url'] !== $entry['create']['public_url'])))) {
                                throw new RuntimeException('The restored environment does not match its destination reservation.');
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
                        throw new RuntimeException('A restored environment changed before completion. Inspect it before continuing.');
                    }
                }
                if ($recovery->kind === 'migration') {
                    foreach ($entries as $entry) {
                        $original = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['worker_id']))->getSite($entry['slug']);
                        if ($original['status'] !== 'stopped' || $original['url'] !== $entry['url'] || $original['port'] !== $entry['port']) {
                            throw new RuntimeException('The source environment is no longer paused. Inspect the migration before switching routing.');
                        }
                    }
                    if (! $recovery->routing['complete']) {
                        app(CloudflareRouting::class)->moveSiteRoutes($recovery->routing['routes'], $recovery->destination_worker_id,
                            collect($entries)->mapWithKeys(fn ($entry) => [$entry['environment_id'] => $entry['result']['port']])->all());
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
            throw new RuntimeException('This operation is already being processed.', previous: $exception);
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
            }
            $site->environments()->where('worker_action_pending', 'recovery:'.$recovery->id)
                ->update(['worker_action_pending' => null, 'status_revision' => DB::raw('status_revision + 1')]);
            $site->forceFill(['sync_applied_at' => null, 'sync_error' => null])->saveOrFail();
            $current->update(['state' => 'ready', 'phase' => 'complete', 'finished_at' => now(), 'error' => null]);
        });
    }
}
