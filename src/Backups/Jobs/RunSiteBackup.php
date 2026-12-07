<?php

namespace MM\Aeris\Backups\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Throwable;

class RunSiteBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 360;

    public int $timeout = 1050;

    public int $backoff = 15;

    /**
     * Queue only a durable identifier.
     *
     * @param  string  $backupId  Backup UUID.
     * @return void
     */
    public function __construct(public string $backupId) {}

    /**
     * Poll until the worker and portal have completed the backup.
     *
     * @param  SiteBackups  $backups  Backup gateway.
     * @return void
     */
    public function handle(SiteBackups $backups): void
    {
        $backup = SiteBackup::find($this->backupId);
        if ($backup === null || ! in_array($backup->state, ['queued', 'running', 'transferring'], true)) {
            return;
        }
        try {
            $backup = $backups->reconcile($backup);
        } catch (Throwable $exception) {
            $changed = SiteBackup::whereKey($backup->id)->whereIn('state', ['queued', 'running', 'transferring'])->update(['error' => $exception instanceof RuntimeException ? $exception->getMessage()
                : Copy::text('messages.sites.backups.jobs.the-backup-could-not-continue-we-will')]);
            if ($changed) {
                OperationTelemetry::model($backup, 'monitoring_failed');
            }
            throw $exception;
        }
        if (in_array($backup->state, ['queued', 'running', 'transferring'], true)) {
            SiteBackup::whereKey($backup->id)->whereIn('state', ['queued', 'running', 'transferring'])->update(['error' => null]);
            $this->release(10);
        }
    }

    /**
     * Retain the environment fence if the worker outcome is unconfirmed.
     *
     * @param  Throwable|null  $exception  Monitoring failure.
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        DB::transaction(function (): void {
            $changed = SiteBackup::whereKey($this->backupId)->whereIn('state', ['queued', 'running', 'transferring'])
                ->update(['state' => 'unknown', 'error' => Copy::text('messages.sites.backups.jobs.backup-monitoring-could-not-confirm-the-worker')]);
            if ($changed && ($backup = SiteBackup::find($this->backupId))) {
                OperationTelemetry::model($backup, 'monitoring_failed');
                app(AlertEvents::class)->operation($backup);
            }
        });
    }
}
