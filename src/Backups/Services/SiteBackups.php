<?php

namespace MM\Aeris\Backups\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Backups\Jobs\RunSiteBackup;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Throwable;

class SiteBackups
{
    /**
     * Inventory an existing or planned runtime snapshot without starting another worker backup.
     *
     * @param  RuntimeUpgradeRun  $run  Durable runtime operation owning the worker snapshot UUID.
     * @return SiteBackup Snapshot queued for verified private archival.
     */
    public function reserveForRuntimeUpgrade(RuntimeUpgradeRun $run): SiteBackup
    {
        return DB::transaction(function () use ($run): SiteBackup {
            $site = Site::lockForUpdate()->findOrFail($run->site_id);
            $run = RuntimeUpgradeRun::lockForUpdate()->findOrFail($run->id);
            abort_unless($site->organization_id === $run->organization_id, 409);
            if ($existing = SiteBackup::find($run->id)) {
                $this->runtimeRun($existing);

                return $existing;
            }
            $environment = $site->environments()->findOrFail($run->site_environment_id);
            abort_unless($environment->worker_connection_id === $run->worker_connection_id
                && $environment->worker_site_slug === $run->worker_site_slug, 409);
            $backup = new SiteBackup([
                'organization_id' => $run->organization_id, 'site_id' => $run->site_id,
                'site_environment_id' => $run->site_environment_id, 'worker_connection_id' => $run->worker_connection_id,
                'worker_site_slug' => $run->worker_site_slug, 'site_slug' => $site->slug, 'environment' => $environment->name,
                'reservation_action' => 'runtime:'.$run->id, 'storage_disk' => $this->configuredDisk($site), 'provenance' => 'runtime', 'keep_stopped' => true,
            ]);
            $backup->id = $run->id;
            $backup->created_at = $run->created_at;
            $backup->saveOrFail();
            DB::afterCommit(fn () => RunSiteBackup::dispatch($backup->id));

            return $backup->fresh();
        });
    }

    /**
     * Describe the backup's saved destination rather than the current storage selection.
     *
     * @param  SiteBackup  $backup  Backup with its immutable storage handle.
     * @return string Display-safe destination label without credentials or profile handles.
     */
    public function storageLocation(SiteBackup $backup): string
    {
        return $this->isNativeDisk($backup->storage_disk)
            ? app(BackupLocations::class)->label($backup->storage_disk)
            : Copy::text('pages.backups.table.location-aeris', ['disk' => $backup->storage_disk ?? 'local']);
    }

    /**
     * Reserve a destination snapshot within an approved sync's collection fence.
     *
     * @param  SiteEnvironment  $environment  Locked sync destination.
     * @param  SiteSyncRun  $run  Durable owner of the reservation.
     * @return SiteBackup The snapshot advanced before any sync mutation.
     */
    public function reserveForSync(SiteEnvironment $environment, SiteSyncRun $run): SiteBackup
    {
        abort_unless($environment->worker_action_pending === 'sync:'.$run->id, 409);
        $disk = $this->configuredDisk($environment->site);

        return SiteBackup::create([
            'organization_id' => $environment->site->organization_id, 'site_id' => $environment->site_id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $environment->site->slug,
            'environment' => $environment->name, 'reservation_action' => $environment->worker_action_pending, 'storage_disk' => $disk, 'provenance' => 'sync',
        ]);
    }

    /**
     * Open and verify one private archive before allowing a destination mutation.
     *
     * @param  SiteBackup  $backup  Completed inventory record.
     * @return resource Verified readable stream, owned by the caller.
     */
    public function openVerified(SiteBackup $backup)
    {
        if ($backup->state !== 'ready' || $backup->size === null || $backup->sha256 === null) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.the-private-backup-file-is-missing-or-incomplete'));
        }

        $disk = $this->disk($backup->storage_disk);
        $path = 'site-backups/'.$backup->id.'.tar.gz';
        $this->protectLocalPath($backup->storage_disk, $disk, $path);

        return $this->readVerified($disk, $path, $backup->size, $backup->sha256);
    }

    /**
     * Verify a selective worker bundle in private staging before forwarding it.
     *
     * @param  AerisWorker  $source  Approved source worker.
     * @param  AerisWorker  $destination  Approved destination worker.
     * @param  string  $sourceSlug  Source worker identifier.
     * @param  string  $destinationSlug  Destination worker identifier.
     * @param  string  $id  Approved synchronization UUID.
     * @param  int  $size  Source-reported byte count.
     * @param  string  $sha256  Source-reported digest.
     * @param  callable  $check  Recheck operation authorization during transfer.
     * @return array<string, mixed> Validated destination receipt.
     */
    public function transferDistributedSync(AerisWorker $source, AerisWorker $destination, string $sourceSlug, string $destinationSlug, string $id, int $size, string $sha256, callable $check): array
    {
        return $this->transferVerifiedDistributedBundle($source, $sourceSlug, $id, $size, $sha256, $check,
            fn ($stream, $progress) => $destination->uploadDistributedSyncBundle($destinationSlug, $id, $stream, $size, $sha256, $progress));
    }

    /**
     * Transfer a verified theme seed to the destination's private restore staging.
     *
     * @param  AerisWorker  $source  Approved source worker.
     * @param  AerisWorker  $destination  Approved destination worker.
     * @param  string  $sourceSlug  Source worker identifier.
     * @param  string  $id  Approved operation UUID.
     * @param  int  $size  Source-reported byte count.
     * @param  string  $sha256  Source-reported digest.
     * @param  callable  $check  Recheck operation authorization during transfer.
     * @return void
     */
    public function transferThemeSeed(AerisWorker $source, AerisWorker $destination, string $sourceSlug, string $id, int $size, string $sha256, callable $check): void
    {
        $this->transferVerifiedDistributedBundle($source, $sourceSlug, $id, $size, $sha256, $check,
            function ($stream, $progress) use ($destination, $id, $size, $sha256): void {
                $destination->uploadRestore($id, $stream, $size, $sha256, $progress);
            });
    }

    /**
     * Stage and verify worker bytes before forwarding them to a destination.
     *
     * @param  AerisWorker  $source  Approved source worker.
     * @param  string  $sourceSlug  Source worker identifier.
     * @param  string  $id  Approved operation UUID.
     * @param  int  $size  Expected byte count.
     * @param  string  $sha256  Expected digest.
     * @param  callable  $check  Recheck operation authorization during transfer.
     * @param  callable  $upload  Upload the verified stream.
     * @return mixed The destination receipt.
     */
    private function transferVerifiedDistributedBundle(AerisWorker $source, string $sourceSlug, string $id, int $size, string $sha256, callable $check, callable $upload): mixed
    {
        $stream = $this->stagingStream();
        try {
            $lastCheck = 0.0;
            $progress = static function () use ($check, &$lastCheck): void {
                if (microtime(true) - $lastCheck >= 0.5) {
                    $check();
                    $lastCheck = microtime(true);
                }
            };
            $check();
            $source->downloadDistributedSyncBundle($sourceSlug, $id, $stream, $progress);
            $check();
            $this->verifyStream($stream, $size, $sha256);
            $check();
            $receipt = $upload($stream, $progress);
            $check();

            return $receipt;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Reserve a safety or migration snapshot inside a recovery's existing fence.
     *
     * @param  SiteEnvironment  $environment  Locked recovery environment.
     * @param  SiteRecovery  $recovery  Durable owner of the reservation.
     * @param  bool  $keepStopped  Keep migration sources quiesced after their snapshot.
     * @return SiteBackup Durable snapshot, advanced by the recovery job.
     */
    public function reserveForRecovery(SiteEnvironment $environment, SiteRecovery $recovery, bool $keepStopped = false): SiteBackup
    {
        abort_unless($environment->worker_action_pending === 'recovery:'.$recovery->id, 409);
        $disk = $this->configuredDisk($environment->site);

        return SiteBackup::create([
            'organization_id' => $environment->site->organization_id, 'site_id' => $environment->site_id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $environment->site->slug,
            'environment' => $environment->name, 'reservation_action' => $environment->worker_action_pending,
            'keep_stopped' => $keepStopped, 'site_recovery_id' => $recovery->id, 'storage_disk' => $disk, 'provenance' => 'recovery',
        ]);
    }

    /**
     * Reserve a site backup before dispatching its worker operation.
     *
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @param  bool  $scheduled  Whether the backup was scheduled.
     * @return SiteBackup Durable operation.
     */
    public function queue(SiteEnvironment $environment, bool $scheduled = false): SiteBackup
    {
        $connection = config('queue.default');
        $driver = config('queue.connections.'.$connection.'.driver');
        if (! in_array($driver, ['database', 'redis'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 1050) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.configure-a-database-or-redis-queue-with'));
        }
        try {
            return Cache::lock('site-automation:'.$environment->site_id, 240)->block(5, function () use ($environment, $scheduled): SiteBackup {
                return DB::transaction(function () use ($environment, $scheduled): SiteBackup {
                    $site = Site::lockForUpdate()->findOrFail($environment->site_id);
                    $current = SiteEnvironment::whereKey($environment->id)->lockForUpdate()->firstOrFail();
                    $operations = app(SiteEnvironmentOperations::class);
                    $operations->assertSnapshot($current, $environment);
                    $operations->assertSyncIdle($current->site);
                    $operations->assertIdle($current);
                    abort_unless($current->status === 'ready', 409, Copy::text('messages.shared.guards.start-the-environment-before-creating-a-backup'));
                    $operations->workerForIndividual($current);
                    $operations->assertThemeEditingClosed($current->site);
                    $backup = SiteBackup::create([
                        'organization_id' => $current->site->organization_id,
                        'site_id' => $current->site_id,
                        'site_environment_id' => $current->id,
                        'worker_connection_id' => $current->worker_connection_id,
                        'worker_site_slug' => $current->worker_site_slug,
                        'site_slug' => $current->site->slug,
                        'environment' => $current->name,
                        'storage_disk' => $this->configuredDisk($site),
                        'provenance' => $scheduled ? 'scheduled' : 'manual',
                    ]);
                    $current->update(['worker_action_pending' => 'backup', 'status_revision' => $current->status_revision + 1]);
                    DB::afterCommit(function () use ($backup): void {
                        try {
                            RunSiteBackup::dispatch($backup->id);
                            OperationTelemetry::model($backup, 'queued');
                        } catch (Throwable $exception) {
                            report($exception);
                            $backup->update(['state' => 'unknown', 'error' => Copy::text('messages.sites.backups.service.backup-could-not-be-queued-with-a')]);
                            if ($backup->provenance === 'scheduled') {
                                SiteEnvironment::whereKey($backup->site_environment_id)->update([
                                    'scheduled_backup_error' => Copy::text('pages.settings.backups.dispatch-error'),
                                ]);
                            }
                        }
                    });

                    return $backup;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.another-site-operation-is-running-please-retry'), previous: $exception);
        }
    }

    /**
     * Poll the idempotent worker operation and transfer only verified bundles.
     *
     * @param  SiteBackup  $backup  Durable operation.
     * @param  array<string, mixed>|null  $distributedFence  Destination fence when backing up for distributed sync.
     * @param  bool  $inspectOnly  Inspect an existing distributed safety backup without starting it.
     * @return SiteBackup Updated operation.
     */
    public function reconcile(SiteBackup $backup, ?array $distributedFence = null, bool $inspectOnly = false): SiteBackup
    {
        try {
            return Cache::lock('site-backup:'.$backup->id, 1100)->block(5, function () use ($backup, $distributedFence, $inspectOnly): SiteBackup {
                $backup = $backup->fresh();
                if (! in_array($backup->state, ['queued', 'running', 'transferring'], true)) {
                    return $backup;
                }
                if ($backup->provenance === 'runtime') {
                    return $this->reconcileRuntimeBackup($backup);
                }
                $environment = SiteEnvironment::findOrFail($backup->site_environment_id);
                if ($environment->worker_action_pending !== $backup->reservation_action
                    || $environment->worker_connection_id !== $backup->worker_connection_id
                    || $environment->worker_site_slug !== $backup->worker_site_slug) {
                    throw new RuntimeException(Copy::text('messages.sites.backups.service.backup-placement-changed-inspect-the-worker-before'));
                }
                $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($backup->worker_connection_id));
                $this->assertTransferAllowed($backup);
                abort_if($inspectOnly && $distributedFence === null, 409);
                if ($distributedFence !== null) {
                    abort_unless($backup->provenance === 'sync' && ! $backup->keep_stopped
                        && $backup->reservation_action === 'sync:'.($distributedFence['operation_id'] ?? ''), 409);
                    $status = $inspectOnly
                        ? $worker->backupStatus($backup->worker_site_slug, $backup->id)
                        : $worker->startDistributedSyncSafetyBackup($backup->worker_site_slug, $backup->id, $distributedFence);
                } else {
                    $status = $worker->backupStatus($backup->worker_site_slug, $backup->id, true, $backup->keep_stopped);
                }
                if ($backup->keep_stopped && ($status['keep_stopped'] ?? null) !== true) {
                    throw new RuntimeException(Copy::text('messages.sites.backups.service.the-worker-did-not-confirm-a-paused'));
                }
                if (in_array($status['state'], ['queued', 'running'], true)) {
                    DB::transaction(function () use ($backup, $status): void {
                        $this->lockActiveBackup($backup)->update(['state' => 'running', 'phase' => $status['phase']]);
                    });

                    return $backup->fresh();
                }
                if ($status['state'] === 'failed') {
                    $site = $worker->getSite($backup->worker_site_slug);
                    if (! in_array($site['status'], ['ready', 'stopped', 'failed'], true)
                        || $site['url'] !== $environment->url || $site['port'] !== $environment->port) {
                        throw new RuntimeException(Copy::text('messages.sites.backups.service.the-worker-did-not-confirm-a-stable'));
                    }
                    DB::transaction(function () use ($backup, $environment, $site): void {
                        $this->lockActiveBackup($backup);
                        $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
                        abort_unless($current->worker_action_pending === $backup->reservation_action
                            && $current->worker_connection_id === $backup->worker_connection_id
                            && $current->worker_site_slug === $backup->worker_site_slug, 409);
                        $current->update(['worker_action_pending' => $backup->reservation_action !== 'backup' ? $backup->reservation_action : null, 'status' => $site['status'],
                            'error' => $site['error'], 'status_revision' => $current->status_revision + 1]);
                        $backup->update(['state' => 'failed', 'phase' => 'failed', 'finished_at' => now(),
                            'error' => Copy::text('messages.sites.backups.service.the-worker-reported-a-backup-failure-inspect')]);
                    });

                    return $backup->fresh();
                }
                if ($status['state'] !== 'succeeded') {
                    throw new RuntimeException(Copy::text('messages.sites.backups.service.the-worker-no-longer-has-the-expected'));
                }
                DB::transaction(function () use ($backup): void {
                    $this->lockActiveBackup($backup)->update(['state' => 'transferring', 'phase' => 'transferring']);
                });
                $this->transfer($worker, $backup, $status['size'], $status['sha256']);
                $site = $worker->getSite($backup->worker_site_slug);
                if ($site['status'] !== ($backup->keep_stopped ? 'stopped' : 'ready') || $site['url'] !== $environment->url || $site['port'] !== $environment->port) {
                    throw new RuntimeException(Copy::text('messages.sites.backups.service.the-worker-did-not-confirm-the-original'));
                }
                DB::transaction(function () use ($backup, $environment, $status): void {
                    $this->lockActiveBackup($backup);
                    $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
                    abort_unless($current->worker_action_pending === $backup->reservation_action
                        && $current->worker_connection_id === $backup->worker_connection_id
                        && $current->worker_site_slug === $backup->worker_site_slug, 409);
                    $current->update(['worker_action_pending' => $backup->reservation_action !== 'backup' ? $backup->reservation_action : null,
                        'status' => $backup->keep_stopped ? 'stopped' : 'ready',
                        'status_revision' => $current->status_revision + 1]);
                    $backup->update(['state' => 'ready', 'phase' => 'complete', 'size' => $status['size'],
                        'sha256' => $status['sha256'], 'worker_cleanup_pending' => true, 'finished_at' => now()]);
                });
                if ($distributedFence === null) {
                    $this->cleanupWorker($backup->fresh(), $worker);
                }

                return $backup->fresh();
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.this-backup-is-already-being-processed'), previous: $exception);
        }
    }

    /**
     * Delete a settled backup and its private portal and worker copies.
     *
     * @param  SiteBackup  $backup  Authorized inventory entry.
     * @param  bool  $retention  Recheck scheduled retention eligibility before deleting.
     * @return void
     */
    public function delete(SiteBackup $backup, bool $retention = false): void
    {
        try {
            Cache::lock('site-backup-retention:'.($backup->site_environment_id ?? $backup->id), 1200)->block(5, function () use ($backup, $retention): void {
                Cache::lock('site-backup:'.$backup->id, 1100)->block(5, function () use ($backup, $retention): void {
                    $backup = $backup->fresh();
                    if (! $backup || ! in_array($backup->state, ['ready', 'failed'], true)) {
                        throw new RuntimeException(Copy::text('messages.sites.backups.service.only-completed-or-failed-backups-can-be'));
                    }
                    if ($retention && ! app(ScheduledSiteBackups::class)->eligibleForDeletion($backup)) {
                        return;
                    }
                    if (SiteRecovery::where('site_id', $backup->site_id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->get()
                        ->contains(fn ($recovery) => collect($recovery->environments)->contains(fn ($entry) => in_array($backup->id,
                            [$entry['backup_id'] ?? null, $entry['safety_backup_id'] ?? null], true)))) {
                        throw new RuntimeException(Copy::text('messages.sites.backups.service.this-backup-is-needed-by-an-unfinished'));
                    }
                    if (SiteSyncRun::where('safety_backup_id', $backup->id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()) {
                        throw new RuntimeException(Copy::text('messages.sites.backups.service.this-safety-backup-is-needed-by-an'));
                    }
                    if (DemoRequest::where('backup_id', $backup->id)->exists()) {
                        throw new RuntimeException(Copy::text('messages.sites.backups.service.this-backup-is-needed-by-an-unfinished'));
                    }
                    if ($backup->provenance === 'runtime' && RuntimeUpgradeRun::whereKey($backup->id)
                        ->whereNotIn('state', ['succeeded', 'cancelled'])->exists()) {
                        throw new RuntimeException(Copy::text('messages.sites.backups.service.runtime-protected'));
                    }
                    if ($backup->worker_cleanup_pending || ($backup->state === 'failed' && $backup->phase !== 'not_started')) {
                        $connection = WorkerConnection::find($backup->worker_connection_id);
                        if ($connection === null) {
                            throw new RuntimeException(Copy::text('messages.sites.backups.service.the-original-worker-is-unavailable-inspect-and'));
                        }
                        AerisWorker::forConnection($connection)->deleteWorkerBackup($backup->worker_site_slug, $backup->id);
                        $backup->update(['worker_cleanup_pending' => false]);
                    }
                    $disk = $this->disk($backup->storage_disk);
                    foreach (['site-backups/'.$backup->id.'.tar.gz', 'site-backups/'.$backup->id.'.part'] as $path) {
                        $this->protectLocalPath($backup->storage_disk, $disk, $path);
                        try {
                            $deleted = ! $disk->exists($path) || $disk->delete($path);
                        } catch (Throwable) {
                            throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-delete-the-private-backup-file-from-its-recorded-disk'));
                        }
                        if (! $deleted) {
                            throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-delete-the-private-backup-file'));
                        }
                    }
                    $backup->delete();
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.this-backup-is-already-being-processed'), previous: $exception);
        }
    }

    /**
     * Retry removal of worker copies only after the owning synchronization has released both fences.
     *
     * @return int Number of confirmed worker copies removed.
     */
    public function retrySyncWorkerCleanup(): int
    {
        $cleaned = 0;
        SiteBackup::where('provenance', 'sync')->where('state', 'ready')->where('worker_cleanup_pending', true)
            ->orderBy('id')->chunkById(100, function ($backups) use (&$cleaned): void {
                foreach ($backups as $backup) {
                    try {
                        $cleaned += (int) $this->cleanupSettledSyncWorkerCopy($backup);
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $cleaned;
    }

    /**
     * Remove a retained worker copy only for a terminal synchronization.
     *
     * @param  SiteBackup  $backup  Verified portal backup with a retained worker copy.
     * @return bool Whether the worker copy was removed.
     */
    public function cleanupSettledSyncWorkerCopy(SiteBackup $backup): bool
    {
        try {
            return Cache::lock('site-backup:'.$backup->id, 1100)->block(5, function () use ($backup): bool {
                $backup = $backup->fresh();
                if (! $backup || $backup->provenance !== 'sync' || $backup->state !== 'ready' || ! $backup->worker_cleanup_pending
                    || ! SiteSyncRun::where('safety_backup_id', $backup->id)->where('site_id', $backup->site_id)
                        ->where('destination', $backup->environment)->whereIn('state', ['succeeded', 'cancelled'])->exists()
                    || SiteSyncRun::where('safety_backup_id', $backup->id)->whereNotIn('state', ['succeeded', 'cancelled'])->exists()) {
                    return false;
                }
                $connection = WorkerConnection::findOrFail($backup->worker_connection_id);
                AerisWorker::forConnection($connection)->deleteWorkerBackup($backup->worker_site_slug, $backup->id);
                $backup->update(['worker_cleanup_pending' => false]);

                return true;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.this-backup-is-already-being-processed'), previous: $exception);
        }
    }

    /**
     * Remove a verified worker-side copy after the portal owns its bundle.
     *
     * @param  SiteBackup  $backup  Saved inventory entry.
     * @param  AerisWorker  $worker  Original worker connection.
     * @return void
     */
    private function cleanupWorker(SiteBackup $backup, AerisWorker $worker): void
    {
        try {
            $worker->deleteWorkerBackup($backup->worker_site_slug, $backup->id);
            $backup->update(['worker_cleanup_pending' => false]);
        } catch (RuntimeException $exception) {
            report($exception);
            $backup->update(['error' => Copy::text('messages.sites.backups.service.the-portal-saved-the-backup-but-the')]);
        }
    }

    /**
     * Remove a runtime worker copy only after private archival and confirmed runtime settlement.
     *
     * @param  RuntimeUpgradeRun  $run  Runtime operation whose worker fence has been released.
     * @return void
     */
    public function cleanupRuntimeWorkerCopy(RuntimeUpgradeRun $run): void
    {
        Cache::lock('site-backup:'.$run->id, 1100)->block(5, function () use ($run): void {
            $backup = SiteBackup::find($run->id);
            if (! $backup || $backup->provenance !== 'runtime' || $backup->state !== 'ready' || ! $backup->worker_cleanup_pending) {
                return;
            }
            $current = $this->runtimeRun($backup);
            if ($current->state !== 'succeeded' || Site::whereKey($current->site_id)->whereNotNull('emergency_stop_requested_at')->exists()) {
                return;
            }
            $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($backup->worker_connection_id));
            $this->cleanupWorker($backup, $worker);
        });
    }

    /**
     * Validate the immutable relationship between a runtime operation and its snapshot.
     *
     * @param  SiteBackup  $backup  Recorded runtime safety snapshot.
     * @return RuntimeUpgradeRun Matching operation.
     */
    private function runtimeRun(SiteBackup $backup): RuntimeUpgradeRun
    {
        $run = RuntimeUpgradeRun::findOrFail($backup->id);
        if ($backup->provenance !== 'runtime' || $backup->reservation_action !== 'runtime:'.$run->id
            || $backup->site_id !== $run->site_id || $backup->site_environment_id !== $run->site_environment_id
            || $backup->organization_id !== $run->organization_id || $backup->worker_connection_id !== $run->worker_connection_id
            || $backup->worker_site_slug !== $run->worker_site_slug) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.backup-placement-changed-inspect-the-worker-before'));
        }

        return $run;
    }

    /**
     * Archive the worker-owned snapshot without pausing, starting or changing the upgraded environment.
     *
     * @param  SiteBackup  $backup  Existing snapshot inventory entry.
     * @return SiteBackup Current archival state.
     */
    private function reconcileRuntimeBackup(SiteBackup $backup): SiteBackup
    {
        $run = $this->runtimeRun($backup);
        if ($run->state === 'reserved') {
            return $backup;
        }
        if ($run->state === 'cancelled') {
            $backup->update(['state' => 'failed', 'phase' => 'not_started', 'finished_at' => now(),
                'error' => Copy::text('messages.sites.backups.service.runtime-not-started')]);

            return $backup->fresh();
        }
        $this->assertTransferAllowed($backup);
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($backup->worker_connection_id));
        try {
            $status = $worker->backupStatus($backup->worker_site_slug, $backup->id);
        } catch (RuntimeException $exception) {
            if ($exception->getCode() === 404 && in_array($run->state, ['submitted', 'queued', 'running', 'unknown'], true)) {
                $backup->update(['phase' => 'waiting_for_runtime_snapshot']);

                return $backup->fresh();
            }
            if ($exception->getCode() !== 404 || $run->state !== 'failed') {
                throw $exception;
            }
            report($exception);
            $backup->update(['state' => 'failed', 'phase' => 'failed', 'finished_at' => now(),
                'error' => Copy::text('messages.sites.backups.service.runtime-unavailable')]);

            return $backup->fresh();
        }
        if (($status['keep_stopped'] ?? null) !== true) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.the-worker-did-not-confirm-a-paused'));
        }
        if (in_array($status['state'], ['queued', 'running'], true)) {
            $backup->update(['state' => 'running', 'phase' => $status['phase']]);

            return $backup->fresh();
        }
        if ($status['state'] === 'failed') {
            $backup->update(['state' => 'failed', 'phase' => 'failed', 'finished_at' => now(),
                'error' => Copy::text('messages.sites.backups.service.runtime-unavailable')]);

            return $backup->fresh();
        }
        if ($status['state'] !== 'succeeded') {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.the-worker-no-longer-has-the-expected'));
        }
        DB::transaction(fn () => $this->lockActiveBackup($backup)->update(['state' => 'transferring', 'phase' => 'transferring']));
        $this->transfer($worker, $backup, $status['size'], $status['sha256']);
        DB::transaction(function () use ($backup, $status): void {
            $this->lockActiveBackup($backup)->update(['state' => 'ready', 'phase' => 'complete', 'size' => $status['size'],
                'sha256' => $status['sha256'], 'worker_cleanup_pending' => true, 'finished_at' => now(), 'error' => null]);
        });
        if ($this->runtimeRun($backup)->state === 'succeeded') {
            $this->cleanupWorker($backup->fresh(), $worker);
        }

        return $backup->fresh();
    }

    /**
     * Stream and verify a worker bundle before and after private disk storage.
     *
     * @param  AerisWorker  $worker  Source worker.
     * @param  SiteBackup  $backup  Backup identity.
     * @param  int  $size  Worker-reported byte size.
     * @param  string  $sha256  Worker-reported digest.
     * @return void
     */
    private function transfer(AerisWorker $worker, SiteBackup $backup, int $size, string $sha256): void
    {
        $disk = $this->disk($backup->storage_disk);
        $final = 'site-backups/'.$backup->id.'.tar.gz';
        $this->protectLocalPath($backup->storage_disk, $disk, $final, true);
        if ($this->isNativeDisk($backup->storage_disk)) {
            app(BackupLocations::class)->prepare($backup->storage_disk);
        }
        try {
            $exists = $disk->exists($final);
        } catch (Throwable) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-check-the-private-backup-on'));
        }
        if ($exists) {
            $this->assertTransferAllowed($backup);
            $stream = $this->readVerified($disk, $final, $size, $sha256);
            fclose($stream);
            $this->assertTransferAllowed($backup);

            return;
        }
        $stagingPath = null;
        $stream = $this->stagingStream($stagingPath, true);
        try {
            $this->assertTransferAllowed($backup);
            $lastCheck = 0.0;
            $worker->downloadBackup($backup->worker_site_slug, $backup->id, $stream, function () use ($backup, &$lastCheck): void {
                if (microtime(true) - $lastCheck >= 0.5) {
                    $this->assertTransferAllowed($backup);
                    $lastCheck = microtime(true);
                }
            });
            $this->assertTransferAllowed($backup);
            $this->verifyStream($stream, $size, $sha256);
            $this->assertTransferAllowed($backup);
            try {
                $written = $disk->writeStream($final, $stream, ['visibility' => 'private']);
            } catch (Throwable) {
                throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-write-the-private-backup-to'));
            }
            if (! $written) {
                throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-write-the-private-backup-to'));
            }
            $this->assertTransferAllowed($backup);
            $this->protectLocalPath($backup->storage_disk, $disk, $final, true);
        } finally {
            fclose($stream);
            if ($stagingPath !== null && file_exists($stagingPath) && ! unlink($stagingPath)) {
                throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-remove-private-backup-staging'));
            }
        }

        $stored = $this->readVerified($disk, $final, $size, $sha256);
        fclose($stored);
        $this->assertTransferAllowed($backup);
    }

    private function assertTransferAllowed(SiteBackup $backup): void
    {
        if ($backup->provenance === 'runtime') {
            $this->runtimeRun($backup);
        }
        if (Site::whereKey($backup->site_id)->whereNotNull('emergency_stop_requested_at')->exists()
            || ! SiteBackup::whereKey($backup->id)->whereIn('state', ['queued', 'running', 'transferring'])->exists()
            || ($backup->site_recovery_id !== null && ! SiteRecovery::whereKey($backup->site_recovery_id)
                ->whereIn('state', ['queued', 'running'])->exists())) {
            throw new RuntimeException(Copy::text('pages.sites.show.operation-review.transfer-paused'));
        }
    }

    private function lockActiveBackup(SiteBackup $backup): SiteBackup
    {
        $site = Site::lockForUpdate()->findOrFail($backup->site_id);
        if ($site->emergency_stop_requested_at !== null) {
            throw new RuntimeException(Copy::text('pages.sites.show.operation-review.transfer-paused'));
        }
        if ($backup->site_recovery_id !== null) {
            $recovery = SiteRecovery::whereKey($backup->site_recovery_id)->lockForUpdate()->first();
            if (! $recovery || ! in_array($recovery->state, ['queued', 'running'], true)) {
                throw new RuntimeException(Copy::text('pages.sites.show.operation-review.transfer-paused'));
            }
        }
        $current = SiteBackup::whereKey($backup->id)->lockForUpdate()->first();
        if (! $current || ! in_array($current->state, ['queued', 'running', 'transferring'], true)) {
            throw new RuntimeException(Copy::text('pages.sites.show.operation-review.transfer-paused'));
        }

        return $current;
    }

    /**
     * Resolve and validate the site's destination before reserving a new backup.
     *
     * @param  Site  $site  Site owning the backup.
     * @return string The configured Laravel disk name.
     */
    private function configuredDisk(Site $site): string
    {
        $locations = app(BackupLocations::class);
        $location = Site::findOrFail($site->id)->backup_location ?? $locations->defaultLocation();
        if ($location !== BackupLocations::LOCAL) {
            if (! array_key_exists($location, $locations->available())) {
                throw new RuntimeException(Copy::text('messages.backups.location-unavailable', ['location' => $locations->label($location)]));
            }
            $locations->prepare($location);
            $this->disk($location);

            return $location;
        }
        $name = config('aeris.backup_disk', 'local');
        if (! is_string($name) || trim($name) !== $name || $name === '' || $this->isNativeDisk($name)) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.configure-a-valid-named-laravel-disk-in'));
        }
        $this->disk($name);
        $disks = config('filesystems.disks');
        if ($name === 'public' || ($disks[$name]['visibility'] ?? null) === 'public') {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.the-configured-backup-disk-must-not-be'));
        }

        return $name;
    }

    /**
     * Resolve an explicitly configured disk without falling back to another disk.
     *
     * @param  string|null  $name  Saved disk name; null denotes an unsaved legacy local record.
     * @return Filesystem The configured filesystem.
     */
    private function disk(?string $name): Filesystem
    {
        $name ??= 'local';
        if ($this->isNativeDisk($name)) {
            return app(BackupLocations::class)->disk($name);
        }
        $disks = config('filesystems.disks', []);
        if ($name === '' || ! is_array($disks) || ! isset($disks[$name]) || ! is_array($disks[$name])
            || ! is_string($disks[$name]['driver'] ?? null) || $disks[$name]['driver'] === '') {
            throw new RuntimeException(Copy::text('messages.shared.runtime.backup-disk-missing', ['name' => $name]));
        }
        if ($disks[$name]['driver'] === 's3' && ($disks[$name]['stream_reads'] ?? false) !== true) {
            throw new RuntimeException(Copy::text('messages.shared.runtime.backup-disk-streams', ['name' => $name]));
        }
        try {
            $disk = Storage::disk($name);
            if (($disks[$name]['aeris_s3_without_acl'] ?? false) === true) {
                if ($disks[$name]['driver'] !== 's3') {
                    throw new RuntimeException(Copy::text('messages.sites.backups.service.the-no-acl-option-requires-a-laravel'));
                }
                app(CloudflareR2Storage::class)->withoutAcl($disk);
            }

            return $disk;
        } catch (Throwable $exception) {
            throw new RuntimeException(Copy::text('messages.shared.runtime.backup-disk-init', ['name' => $name]), previous: $exception);
        }
    }

    /**
     * Recognize feature-owned location handles without reinterpreting named Laravel disks.
     *
     * @param  string|null  $name  Recorded backup disk name.
     * @return bool Whether the name belongs to a registered backup storage provider.
     */
    private function isNativeDisk(?string $name): bool
    {
        if (! is_string($name) || app(BackupLocations::class)->provider($name) === null) {
            return false;
        }
        $disks = config('filesystems.disks', []);
        if (is_array($disks) && array_key_exists($name, $disks)) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.a-configured-laravel-disk-conflicts-with-a'));
        }

        return true;
    }

    /**
     * Reject local symlinks and secure the local archive directory and file.
     *
     * @param  string|null  $name  Recorded disk name, or legacy local.
     * @param  Filesystem  $disk  Resolved filesystem.
     * @param  string  $path  Archive key.
     * @param  bool  $secure  Create and secure the directory for a write.
     * @return void
     */
    private function protectLocalPath(?string $name, Filesystem $disk, string $path, bool $secure = false): void
    {
        $disks = config('filesystems.disks', []);
        if (($disks[$name ?? 'local']['driver'] ?? null) !== 'local') {
            return;
        }
        $directory = $disk->path('site-backups');
        $file = $disk->path($path);
        if (is_link($directory) || is_link($file)) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.private-backup-storage-contains-an-unsafe-symbolic'));
        }
        if ($secure && ((! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))
            || ! chmod($directory, 0700) || (file_exists($file) && ! chmod($file, 0600)))) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-secure-the-private-backup-storage'));
        }
    }

    /**
     * Copy an archive into a seekable private stream and verify its stored bytes.
     *
     * @param  Filesystem  $disk  Recorded filesystem.
     * @param  string  $path  Archive key.
     * @param  int  $size  Expected byte count.
     * @param  string  $sha256  Expected digest.
     * @return resource Verified seekable stream owned by the caller.
     */
    private function readVerified(Filesystem $disk, string $path, int $size, string $sha256)
    {
        try {
            $source = $disk->readStream($path);
        } catch (Throwable) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-read-the-private-backup-from'));
        }
        if (! is_resource($source)) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.the-private-backup-file-is-missing-or-unreadable'));
        }
        try {
            $stream = $this->stagingStream();
            try {
                if (stream_copy_to_stream($source, $stream) === false) {
                    throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-read-the-complete-private-backup'));
                }
                $this->verifyStream($stream, $size, $sha256);

                return $stream;
            } catch (Throwable $exception) {
                fclose($stream);
                throw $exception;
            }
        } finally {
            fclose($source);
        }
    }

    /**
     * Validate the bytes of a seekable stream and rewind it for consumption.
     *
     * @param  resource  $stream  Staged archive.
     * @param  int  $size  Expected byte count.
     * @param  string  $sha256  Expected digest.
     * @return void
     */
    private function verifyStream($stream, int $size, string $sha256): void
    {
        if (! fflush($stream) || ! rewind($stream)) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-prepare-the-private-backup-for'));
        }
        $hash = hash_init('sha256');
        $bytes = hash_update_stream($hash, $stream);
        if ($bytes !== $size || ! hash_equals($sha256, hash_final($hash)) || ! rewind($stream)) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.the-backup-failed-integrity-validation-no-restore'));
        }
    }

    /**
     * Create a private seekable staging file outside public storage.
     *
     * @param  string|null  $path  Receives the staging path when it must remain named.
     * @param  bool  $keepPath  Keep the path available for multipart upload drivers.
     * @return resource Private read/write stream owned by the caller.
     */
    private function stagingStream(?string &$path = null, bool $keepPath = false)
    {
        $root = storage_path('app/private');
        $directory = $root.'/site-backup-staging';
        if (is_link($root) || is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))
            || ! chmod($directory, 0700)) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.private-backup-staging-is-unavailable'));
        }
        $file = $directory.'/'.bin2hex(random_bytes(24));
        $stream = fopen($file, 'x+b');
        if ($stream === false) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-create-private-backup-staging'));
        }
        if (! chmod($file, 0600) || (! $keepPath && ! unlink($file))) {
            fclose($stream);
            @unlink($file);
            throw new RuntimeException(Copy::text('messages.sites.backups.service.could-not-secure-private-backup-staging'));
        }
        $path = $keepPath ? $file : null;

        return $stream;
    }
}
