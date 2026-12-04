<?php

namespace MM\Aeris\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Jobs\RunSiteBackup;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Throwable;

class SiteBackups
{
    /**
     * Describe the backup's saved destination rather than the current storage selection.
     *
     * @param  SiteBackup  $backup  Backup with its immutable storage handle.
     * @return string Display-safe destination label without credentials or profile handles.
     */
    public function storageLocation(SiteBackup $backup): string
    {
        return $this->isNativeDisk($backup->storage_disk)
            ? Copy::text('backups.table.location-r2')
            : Copy::text('backups.table.location-aeris', ['disk' => $backup->storage_disk ?? 'local']);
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
        $disk = $this->configuredDisk();

        return SiteBackup::create([
            'organization_id' => $environment->site->organization_id, 'site_id' => $environment->site_id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $environment->site->slug,
            'environment' => $environment->name, 'reservation_action' => $environment->worker_action_pending, 'storage_disk' => $disk,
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
            throw new RuntimeException(Copy::text('messages.site-backups.the-private-backup-file-is-missing-or-ac74a5d'));
        }

        $disk = $this->disk($backup->storage_disk);
        $path = 'site-backups/'.$backup->id.'.tar.gz';
        $this->protectLocalPath($backup->storage_disk, $disk, $path);

        return $this->readVerified($disk, $path, $backup->size, $backup->sha256);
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
        $disk = $this->configuredDisk();

        return SiteBackup::create([
            'organization_id' => $environment->site->organization_id, 'site_id' => $environment->site_id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $environment->site->slug,
            'environment' => $environment->name, 'reservation_action' => $environment->worker_action_pending,
            'keep_stopped' => $keepStopped, 'site_recovery_id' => $recovery->id, 'storage_disk' => $disk,
        ]);
    }

    /**
     * Reserve a site backup before dispatching its worker operation.
     *
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @return SiteBackup Durable operation.
     */
    public function queue(SiteEnvironment $environment): SiteBackup
    {
        $disk = $this->configuredDisk();
        $connection = config('queue.default');
        $driver = config('queue.connections.'.$connection.'.driver');
        if (! in_array($driver, ['database', 'redis'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 1050) {
            throw new RuntimeException(Copy::text('messages.site-backups.configure-a-database-or-redis-queue-with-ad9c750'));
        }
        try {
            return Cache::lock('site-automation:'.$environment->site_id, 240)->block(5, function () use ($environment, $disk): SiteBackup {
                return DB::transaction(function () use ($environment, $disk): SiteBackup {
                    $current = SiteEnvironment::whereKey($environment->id)->lockForUpdate()->firstOrFail();
                    $operations = app(SiteEnvironmentOperations::class);
                    $operations->assertSnapshot($current, $environment);
                    $operations->assertSyncIdle($current->site);
                    $operations->assertIdle($current);
                    abort_unless($current->status === 'ready', 409, Copy::text('messages.guards.start-the-environment-before-creating-a-backup-fd08b39'));
                    $operations->workerFor($current);
                    $operations->assertThemeEditingClosed($current->site);
                    $backup = SiteBackup::create([
                        'organization_id' => $current->site->organization_id,
                        'site_id' => $current->site_id,
                        'site_environment_id' => $current->id,
                        'worker_connection_id' => $current->worker_connection_id,
                        'worker_site_slug' => $current->worker_site_slug,
                        'site_slug' => $current->site->slug,
                        'environment' => $current->name,
                        'storage_disk' => $disk,
                    ]);
                    $current->update(['worker_action_pending' => 'backup', 'status_revision' => $current->status_revision + 1]);
                    DB::afterCommit(function () use ($backup): void {
                        try {
                            RunSiteBackup::dispatch($backup->id);
                        } catch (Throwable $exception) {
                            report($exception);
                            $backup->update(['state' => 'unknown', 'error' => Copy::text('messages.site-backups.backup-could-not-be-queued-with-a-6b75258')]);
                        }
                    });

                    return $backup;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-backups.another-site-operation-is-running-please-retry-c898053'), previous: $exception);
        }
    }

    /**
     * Poll the idempotent worker operation and transfer only verified bundles.
     *
     * @param  SiteBackup  $backup  Durable operation.
     * @return SiteBackup Updated operation.
     */
    public function reconcile(SiteBackup $backup): SiteBackup
    {
        try {
            return Cache::lock('site-backup:'.$backup->id, 1100)->block(5, function () use ($backup): SiteBackup {
                $backup = $backup->fresh();
                if (! in_array($backup->state, ['queued', 'running', 'transferring'], true)) {
                    return $backup;
                }
                $environment = SiteEnvironment::findOrFail($backup->site_environment_id);
                if ($environment->worker_action_pending !== $backup->reservation_action
                    || $environment->worker_connection_id !== $backup->worker_connection_id
                    || $environment->worker_site_slug !== $backup->worker_site_slug) {
                    throw new RuntimeException(Copy::text('messages.site-backups.backup-placement-changed-inspect-the-worker-before-08796a0'));
                }
                $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($backup->worker_connection_id));
                $status = $worker->backupStatus($backup->worker_site_slug, $backup->id, true, $backup->keep_stopped);
                if ($backup->keep_stopped && ($status['keep_stopped'] ?? null) !== true) {
                    throw new RuntimeException(Copy::text('messages.site-backups.the-worker-did-not-confirm-a-paused-1f0d43b'));
                }
                if (in_array($status['state'], ['queued', 'running'], true)) {
                    $backup->update(['state' => 'running', 'phase' => $status['phase']]);

                    return $backup->fresh();
                }
                if ($status['state'] === 'failed') {
                    $site = $worker->getSite($backup->worker_site_slug);
                    if (! in_array($site['status'], ['ready', 'stopped', 'failed'], true)
                        || $site['url'] !== $environment->url || $site['port'] !== $environment->port) {
                        throw new RuntimeException(Copy::text('messages.site-backups.the-worker-did-not-confirm-a-stable-6ffeed2'));
                    }
                    DB::transaction(function () use ($backup, $environment, $site): void {
                        $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
                        abort_unless($current->worker_action_pending === $backup->reservation_action
                            && $current->worker_connection_id === $backup->worker_connection_id
                            && $current->worker_site_slug === $backup->worker_site_slug, 409);
                        $current->update(['worker_action_pending' => $backup->reservation_action !== 'backup' ? $backup->reservation_action : null, 'status' => $site['status'],
                            'error' => $site['error'], 'status_revision' => $current->status_revision + 1]);
                        $backup->update(['state' => 'failed', 'phase' => 'failed', 'finished_at' => now(),
                            'error' => Copy::text('messages.site-backups.the-worker-reported-a-backup-failure-inspect-2dd4358')]);
                    });

                    return $backup->fresh();
                }
                if ($status['state'] !== 'succeeded') {
                    throw new RuntimeException(Copy::text('messages.site-backups.the-worker-no-longer-has-the-expected-89011ab'));
                }
                $backup->update(['state' => 'transferring', 'phase' => 'transferring']);
                $this->transfer($worker, $backup, $status['size'], $status['sha256']);
                $site = $worker->getSite($backup->worker_site_slug);
                if ($site['status'] !== ($backup->keep_stopped ? 'stopped' : 'ready') || $site['url'] !== $environment->url || $site['port'] !== $environment->port) {
                    throw new RuntimeException(Copy::text('messages.site-backups.the-worker-did-not-confirm-the-original-34e0c51'));
                }
                DB::transaction(function () use ($backup, $environment, $status): void {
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
                $this->cleanupWorker($backup->fresh(), $worker);

                return $backup->fresh();
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-backups.this-backup-is-already-being-processed-8daf3ab'), previous: $exception);
        }
    }

    /**
     * Delete a settled backup and its private portal and worker copies.
     *
     * @param  SiteBackup  $backup  Authorized inventory entry.
     * @return void
     */
    public function delete(SiteBackup $backup): void
    {
        try {
            Cache::lock('site-backup:'.$backup->id, 1100)->block(5, function () use ($backup): void {
                $backup = $backup->fresh();
                if (! $backup || ! in_array($backup->state, ['ready', 'failed'], true)) {
                    throw new RuntimeException(Copy::text('messages.site-backups.only-completed-or-failed-backups-can-be-c1504ee'));
                }
                if (SiteRecovery::where('site_id', $backup->site_id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->get()
                    ->contains(fn ($recovery) => collect($recovery->environments)->contains(fn ($entry) => in_array($backup->id,
                        [$entry['backup_id'] ?? null, $entry['safety_backup_id'] ?? null], true)))) {
                    throw new RuntimeException(Copy::text('messages.site-backups.this-backup-is-needed-by-an-unfinished-ffbb149'));
                }
                if (SiteSyncRun::where('safety_backup_id', $backup->id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()) {
                    throw new RuntimeException(Copy::text('messages.site-backups.this-safety-backup-is-needed-by-an-5286194'));
                }
                if ($backup->worker_cleanup_pending || $backup->state === 'failed') {
                    $connection = WorkerConnection::find($backup->worker_connection_id);
                    if ($connection === null) {
                        throw new RuntimeException(Copy::text('messages.site-backups.the-original-worker-is-unavailable-inspect-and-b63c22b'));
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
                        throw new RuntimeException(Copy::text('messages.site-backups.could-not-delete-the-private-backup-file-3cdb8ce'));
                    }
                    if (! $deleted) {
                        throw new RuntimeException(Copy::text('messages.site-backups.could-not-delete-the-private-backup-file-deb1c17'));
                    }
                }
                $backup->delete();
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-backups.this-backup-is-already-being-processed-8daf3ab'), previous: $exception);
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
            $backup->update(['error' => Copy::text('messages.site-backups.the-portal-saved-the-backup-but-the-48c1463')]);
        }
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
            app(CloudflareR2Storage::class)->assertPrivate($backup->storage_disk);
        }
        try {
            $exists = $disk->exists($final);
        } catch (Throwable) {
            throw new RuntimeException(Copy::text('messages.site-backups.could-not-check-the-private-backup-on-313bb87'));
        }
        if ($exists) {
            $stream = $this->readVerified($disk, $final, $size, $sha256);
            fclose($stream);

            return;
        }
        $stagingPath = null;
        $stream = $this->stagingStream($stagingPath, true);
        try {
            $worker->downloadBackup($backup->worker_site_slug, $backup->id, $stream);
            $this->verifyStream($stream, $size, $sha256);
            try {
                $written = $disk->writeStream($final, $stream, ['visibility' => 'private']);
            } catch (Throwable) {
                throw new RuntimeException(Copy::text('messages.site-backups.could-not-write-the-private-backup-to-37ea5bc'));
            }
            if (! $written) {
                throw new RuntimeException(Copy::text('messages.site-backups.could-not-write-the-private-backup-to-37ea5bc'));
            }
            $this->protectLocalPath($backup->storage_disk, $disk, $final, true);
        } finally {
            fclose($stream);
            if ($stagingPath !== null && file_exists($stagingPath) && ! unlink($stagingPath)) {
                throw new RuntimeException(Copy::text('messages.site-backups.could-not-remove-private-backup-staging-01ed517'));
            }
        }

        $stored = $this->readVerified($disk, $final, $size, $sha256);
        fclose($stored);
    }

    /**
     * Resolve and validate the configured disk before reserving a new backup.
     *
     * @return string The configured Laravel disk name.
     */
    private function configuredDisk(): string
    {
        $r2 = app(CloudflareR2Storage::class)->selectedDisk();
        if ($r2 !== null) {
            $this->disk($r2);

            return $r2;
        }
        $name = config('aeris.backup_disk', 'local');
        if (! is_string($name) || trim($name) !== $name || $name === '' || $this->isNativeDisk($name)) {
            throw new RuntimeException(Copy::text('messages.site-backups.configure-a-valid-named-laravel-disk-in-c23cc3f'));
        }
        $this->disk($name);
        $disks = config('filesystems.disks');
        if ($name === 'public' || ($disks[$name]['visibility'] ?? null) === 'public') {
            throw new RuntimeException(Copy::text('messages.site-backups.the-configured-backup-disk-must-not-be-0309bc5'));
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
            return app(CloudflareR2Storage::class)->disk($name);
        }
        $disks = config('filesystems.disks', []);
        if ($name === '' || ! is_array($disks) || ! isset($disks[$name]) || ! is_array($disks[$name])
            || ! is_string($disks[$name]['driver'] ?? null) || $disks[$name]['driver'] === '') {
            throw new RuntimeException(Copy::text('messages.runtime.backup-disk-missing', ['name' => $name]));
        }
        if ($disks[$name]['driver'] === 's3' && ($disks[$name]['stream_reads'] ?? false) !== true) {
            throw new RuntimeException(Copy::text('messages.runtime.backup-disk-streams', ['name' => $name]));
        }
        try {
            $disk = Storage::disk($name);
            if (($disks[$name]['aeris_s3_without_acl'] ?? false) === true) {
                if ($disks[$name]['driver'] !== 's3') {
                    throw new RuntimeException(Copy::text('messages.site-backups.the-no-acl-option-requires-a-laravel-f4fec43'));
                }
                app(CloudflareR2Storage::class)->withoutAcl($disk);
            }

            return $disk;
        } catch (Throwable $exception) {
            throw new RuntimeException(Copy::text('messages.runtime.backup-disk-init', ['name' => $name]), previous: $exception);
        }
    }

    /**
     * Recognize reserved R2 handles without reinterpreting named Laravel disks.
     *
     * @param  string|null  $name  Recorded backup disk name.
     * @return bool Whether the name is an unambiguous native R2 handle.
     */
    private function isNativeDisk(?string $name): bool
    {
        if (! is_string($name) || ! preg_match('/\Aaeris-r2:[a-f0-9]{64}\z/', $name)) {
            return false;
        }
        $disks = config('filesystems.disks', []);
        if (is_array($disks) && array_key_exists($name, $disks)) {
            throw new RuntimeException(Copy::text('messages.site-backups.a-configured-laravel-disk-conflicts-with-a-c1db221'));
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
            throw new RuntimeException(Copy::text('messages.site-backups.private-backup-storage-contains-an-unsafe-symbolic-e37efa5'));
        }
        if ($secure && ((! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))
            || ! chmod($directory, 0700) || (file_exists($file) && ! chmod($file, 0600)))) {
            throw new RuntimeException(Copy::text('messages.site-backups.could-not-secure-the-private-backup-storage-dddac36'));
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
            throw new RuntimeException(Copy::text('messages.site-backups.could-not-read-the-private-backup-from-a6633f8'));
        }
        if (! is_resource($source)) {
            throw new RuntimeException(Copy::text('messages.site-backups.the-private-backup-file-is-missing-or-b16088c'));
        }
        try {
            $stream = $this->stagingStream();
            try {
                if (stream_copy_to_stream($source, $stream) === false) {
                    throw new RuntimeException(Copy::text('messages.site-backups.could-not-read-the-complete-private-backup-8189310'));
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
            throw new RuntimeException(Copy::text('messages.site-backups.could-not-prepare-the-private-backup-for-c3eaa99'));
        }
        $hash = hash_init('sha256');
        $bytes = hash_update_stream($hash, $stream);
        if ($bytes !== $size || ! hash_equals($sha256, hash_final($hash)) || ! rewind($stream)) {
            throw new RuntimeException(Copy::text('messages.site-backups.the-backup-failed-integrity-validation-no-restore-16f73bd'));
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
            throw new RuntimeException(Copy::text('messages.site-backups.private-backup-staging-is-unavailable-145686c'));
        }
        $file = $directory.'/'.bin2hex(random_bytes(24));
        $stream = fopen($file, 'x+b');
        if ($stream === false) {
            throw new RuntimeException(Copy::text('messages.site-backups.could-not-create-private-backup-staging-b392d39'));
        }
        if (! chmod($file, 0600) || (! $keepPath && ! unlink($file))) {
            fclose($stream);
            @unlink($file);
            throw new RuntimeException(Copy::text('messages.site-backups.could-not-secure-private-backup-staging-3894cc1'));
        }
        $path = $keepPath ? $file : null;

        return $stream;
    }
}
