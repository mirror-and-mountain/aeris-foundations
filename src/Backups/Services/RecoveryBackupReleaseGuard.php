<?php

namespace MM\Aeris\Backups\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class RecoveryBackupReleaseGuard
{
    public function whileInactive(SiteRecovery $recovery, Closure $release): void
    {
        $locks = [];
        try {
            $backups = SiteBackup::where('site_recovery_id', $recovery->id)->orderBy('id')->get();
            $expected = collect($recovery->environments)->flatMap(function ($entry) use ($recovery) {
                $ids = [$entry['safety_backup_id'] ?? null];
                if ($recovery->kind !== 'restore') {
                    $ids[] = $entry['backup_id'] ?? null;
                }

                return array_filter($ids);
            })->unique();
            if ($expected->diff($backups->modelKeys())->isNotEmpty()) {
                throw new RuntimeException(Copy::text('pages.sites.show.operation-review.backup-unconfirmed'));
            }
            foreach ($backups as $backup) {
                $lock = Cache::lock('site-backup:'.$backup->id, 1100);
                if (! $lock->get()) {
                    throw new RuntimeException(Copy::text('pages.sites.show.operation-review.transfer-active'));
                }
                $locks[] = $lock;
            }
            foreach ($backups as $backup) {
                $backup = $backup->fresh();
                if (! $backup || ! in_array($backup->state, ['ready', 'failed'], true)) {
                    throw new RuntimeException(Copy::text('pages.sites.show.operation-review.transfer-active'));
                }
                $connection = WorkerConnection::find($backup->worker_connection_id);
                if (! $connection) {
                    throw new RuntimeException(Copy::text('pages.sites.show.operation-review.backup-unconfirmed'));
                }
                try {
                    $status = AerisWorker::forConnection($connection)->backupStatus($backup->worker_site_slug, $backup->id);
                } catch (RuntimeException $exception) {
                    throw new RuntimeException(Copy::text('pages.sites.show.operation-review.backup-unconfirmed'), previous: $exception);
                }
                if (! in_array($status['state'], ['succeeded', 'failed', 'deleted'], true)) {
                    throw new RuntimeException(Copy::text('pages.sites.show.operation-review.backup-active'));
                }
            }
            $release();
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }
}
