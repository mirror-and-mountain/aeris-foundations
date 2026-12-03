<?php

namespace MM\Aeris\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Jobs\RunSiteBackup;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\WorkerConnection;
use RuntimeException;
use Throwable;

class SiteBackups
{
    /**
     * Open and verify one private archive before allowing a destination mutation.
     *
     * @param  SiteBackup  $backup  Completed inventory record.
     * @return resource Verified readable stream, owned by the caller.
     */
    public function openVerified(SiteBackup $backup)
    {
        $path = Storage::disk('local')->path('site-backups/'.$backup->id.'.tar.gz');
        if ($backup->state !== 'ready' || $backup->size === null || $backup->sha256 === null
            || is_link($path) || ! is_file($path)) {
            throw new RuntimeException('The private backup file is missing or incomplete.');
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Could not read the private backup.');
        }
        $hash = hash_init('sha256');
        $bytes = hash_update_stream($hash, $stream);
        if ($bytes !== $backup->size || hash_final($hash) !== $backup->sha256 || ! rewind($stream)) {
            fclose($stream);
            throw new RuntimeException('The backup failed integrity validation. No restore was started.');
        }

        return $stream;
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

        return SiteBackup::create([
            'organization_id' => $environment->site->organization_id, 'site_id' => $environment->site_id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $environment->site->slug,
            'environment' => $environment->name, 'reservation_action' => $environment->worker_action_pending,
            'keep_stopped' => $keepStopped, 'site_recovery_id' => $recovery->id,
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
        $connection = config('queue.default');
        $driver = config('queue.connections.'.$connection.'.driver');
        if (! in_array($driver, ['database', 'redis'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 1050) {
            throw new RuntimeException('Configure a database or Redis queue with retry_after above 1050 seconds before creating backups.');
        }
        try {
            return Cache::lock('site-automation:'.$environment->site_id, 240)->block(5, function () use ($environment): SiteBackup {
                return DB::transaction(function () use ($environment): SiteBackup {
                    $current = SiteEnvironment::whereKey($environment->id)->lockForUpdate()->firstOrFail();
                    $operations = app(SiteEnvironmentOperations::class);
                    $operations->assertSnapshot($current, $environment);
                    $operations->assertSyncIdle($current->site);
                    $operations->assertIdle($current);
                    abort_unless($current->status === 'ready', 409, 'Start the environment before creating a backup.');
                    $operations->workerFor($current);
                    $backup = SiteBackup::create([
                        'organization_id' => $current->site->organization_id,
                        'site_id' => $current->site_id,
                        'site_environment_id' => $current->id,
                        'worker_connection_id' => $current->worker_connection_id,
                        'worker_site_slug' => $current->worker_site_slug,
                        'site_slug' => $current->site->slug,
                        'environment' => $current->name,
                    ]);
                    $current->update(['worker_action_pending' => 'backup', 'status_revision' => $current->status_revision + 1]);
                    DB::afterCommit(function () use ($backup): void {
                        try {
                            RunSiteBackup::dispatch($backup->id);
                        } catch (Throwable $exception) {
                            report($exception);
                            $backup->update(['state' => 'unknown', 'error' => 'Backup could not be queued with a confirmed outcome. Inspect the operation before retrying.']);
                        }
                    });

                    return $backup;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('Another site operation is running. Please retry.', previous: $exception);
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
                    throw new RuntimeException('Backup placement changed. Inspect the worker before retrying.');
                }
                $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($backup->worker_connection_id));
                $status = $worker->backupStatus($backup->worker_site_slug, $backup->id, true, $backup->keep_stopped);
                if ($backup->keep_stopped && ($status['keep_stopped'] ?? null) !== true) {
                    throw new RuntimeException('The worker did not confirm a paused migration snapshot.');
                }
                if (in_array($status['state'], ['queued', 'running'], true)) {
                    $backup->update(['state' => 'running', 'phase' => $status['phase']]);

                    return $backup->fresh();
                }
                if ($status['state'] === 'failed') {
                    $site = $worker->getSite($backup->worker_site_slug);
                    if (! in_array($site['status'], ['ready', 'stopped', 'failed'], true)
                        || $site['url'] !== $environment->url || $site['port'] !== $environment->port) {
                        throw new RuntimeException('The worker did not confirm a stable site state after backup failure.');
                    }
                    DB::transaction(function () use ($backup, $environment, $site): void {
                        $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
                        abort_unless($current->worker_action_pending === $backup->reservation_action
                            && $current->worker_connection_id === $backup->worker_connection_id
                            && $current->worker_site_slug === $backup->worker_site_slug, 409);
                        $current->update(['worker_action_pending' => $backup->site_recovery_id ? $backup->reservation_action : null, 'status' => $site['status'],
                            'error' => $site['error'], 'status_revision' => $current->status_revision + 1]);
                        $backup->update(['state' => 'failed', 'phase' => 'failed', 'finished_at' => now(),
                            'error' => 'The worker reported a backup failure. Inspect the worker and site before retrying.']);
                    });

                    return $backup->fresh();
                }
                if ($status['state'] !== 'succeeded') {
                    throw new RuntimeException('The worker no longer has the expected backup. Inspect it before retrying.');
                }
                $backup->update(['state' => 'transferring', 'phase' => 'transferring']);
                $this->transfer($worker, $backup, $status['size'], $status['sha256']);
                $site = $worker->getSite($backup->worker_site_slug);
                if ($site['status'] !== ($backup->keep_stopped ? 'stopped' : 'ready') || $site['url'] !== $environment->url || $site['port'] !== $environment->port) {
                    throw new RuntimeException('The worker did not confirm the original site is running. Inspect the site before retrying.');
                }
                DB::transaction(function () use ($backup, $environment, $status): void {
                    $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
                    abort_unless($current->worker_action_pending === $backup->reservation_action
                        && $current->worker_connection_id === $backup->worker_connection_id
                        && $current->worker_site_slug === $backup->worker_site_slug, 409);
                    $current->update(['worker_action_pending' => $backup->site_recovery_id ? $backup->reservation_action : null,
                        'status' => $backup->keep_stopped ? 'stopped' : 'ready',
                        'status_revision' => $current->status_revision + 1]);
                    $backup->update(['state' => 'ready', 'phase' => 'complete', 'size' => $status['size'],
                        'sha256' => $status['sha256'], 'worker_cleanup_pending' => true, 'finished_at' => now()]);
                });
                $this->cleanupWorker($backup->fresh(), $worker);

                return $backup->fresh();
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('This backup is already being processed.', previous: $exception);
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
                    throw new RuntimeException('Only completed or failed backups can be deleted. Resolve any unconfirmed operation first.');
                }
                if (SiteRecovery::where('site_id', $backup->site_id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->get()
                    ->contains(fn ($recovery) => collect($recovery->environments)->contains(fn ($entry) => in_array($backup->id,
                        [$entry['backup_id'] ?? null, $entry['safety_backup_id'] ?? null], true)))) {
                    throw new RuntimeException('This backup is needed by an unfinished restore or move.');
                }
                if ($backup->worker_cleanup_pending || $backup->state === 'failed') {
                    $connection = WorkerConnection::find($backup->worker_connection_id);
                    if ($connection === null) {
                        throw new RuntimeException('The original worker is unavailable. Inspect and clean its temporary backup before deletion.');
                    }
                    AerisWorker::forConnection($connection)->deleteWorkerBackup($backup->worker_site_slug, $backup->id);
                    $backup->update(['worker_cleanup_pending' => false]);
                }
                $disk = Storage::disk('local');
                foreach (['site-backups/'.$backup->id.'.tar.gz', 'site-backups/'.$backup->id.'.part'] as $path) {
                    if ($disk->exists($path) && ! $disk->delete($path)) {
                        throw new RuntimeException('Could not delete the private backup file.');
                    }
                }
                $backup->delete();
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('This backup is already being processed.', previous: $exception);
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
            $backup->update(['error' => 'The portal saved the backup, but the worker temporary copy still needs cleanup.']);
        }
    }

    /**
     * Stream and checksum a worker bundle into private local Laravel storage.
     *
     * @param  AerisWorker  $worker  Source worker.
     * @param  SiteBackup  $backup  Backup identity.
     * @param  int  $size  Worker-reported byte size.
     * @param  string  $sha256  Worker-reported digest.
     * @return void
     */
    private function transfer(AerisWorker $worker, SiteBackup $backup, int $size, string $sha256): void
    {
        $disk = Storage::disk('local');
        if (! $disk->makeDirectory('site-backups')) {
            throw new RuntimeException('Private backup storage is unavailable.');
        }
        $directory = $disk->path('site-backups');
        if (is_link($directory) || ! is_dir($directory) || ! chmod($directory, 0700)) {
            throw new RuntimeException('Private backup storage is unavailable.');
        }
        $final = 'site-backups/'.$backup->id.'.tar.gz';
        $part = 'site-backups/'.$backup->id.'.part';
        $finalPath = $disk->path($final);
        if ($disk->exists($final)) {
            if (is_link($finalPath) || filesize($finalPath) !== $size || hash_file('sha256', $finalPath) !== $sha256) {
                throw new RuntimeException('The existing backup file failed integrity validation.');
            }

            return;
        }
        $partPath = $disk->path($part);
        if (is_link($partPath) || (file_exists($partPath) && ! unlink($partPath))) {
            throw new RuntimeException('Could not clear an interrupted backup transfer.');
        }
        $stream = fopen($partPath, 'x+b');
        if ($stream === false) {
            throw new RuntimeException('Could not create a private backup file.');
        }
        try {
            if (! chmod($partPath, 0600)) {
                throw new RuntimeException('Could not secure the backup file.');
            }
            $worker->downloadBackup($backup->worker_site_slug, $backup->id, $stream);
            clearstatcache(true, $partPath);
            if (! fflush($stream) || filesize($partPath) !== $size || hash_file('sha256', $partPath) !== $sha256) {
                throw new RuntimeException('The transferred backup failed integrity validation.');
            }
        } finally {
            fclose($stream);
        }
        if (! $disk->move($part, $final)) {
            throw new RuntimeException('Could not publish the verified backup.');
        }
    }
}
