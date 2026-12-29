<?php

namespace MM\Aeris\Backups\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Portal\Jobs\RecordsOperationAttempt;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\OperationProblems;
use MM\Aeris\Support\Problems\Problem;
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
     * Record which queue consumer runs each attempt so emergency release can prove it has finished.
     *
     * @return array<int, object> Job middleware.
     */
    public function middleware(): array
    {
        return [new RecordsOperationAttempt('backup', $this->backupId)];
    }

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
            if (OperationProblems::attempt($this->guarded($backup), $backup, $exception)) {
                throw $exception;
            }

            return;
        }
        if (in_array($backup->state, ['queued', 'running', 'transferring'], true)) {
            OperationProblems::clear($this->guarded($backup));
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
                ->update(['state' => 'unknown', 'error' => Copy::text('messages.sites.backups.jobs.backup-monitoring-could-not-confirm-the-worker'),
                    'error_code' => Problem::OutcomeUnconfirmed->value]);
            if ($changed && ($backup = SiteBackup::find($this->backupId))) {
                OperationTelemetry::model($backup, 'monitoring_failed');
                app(AlertEvents::class)->operation($backup);
            }
        });
    }

    /**
     * Scope a query to this job's still-active backup.
     *
     * @param  SiteBackup  $backup  Backup being advanced.
     * @return Builder Guarded query.
     */
    private function guarded(SiteBackup $backup): Builder
    {
        return SiteBackup::whereKey($backup->id)->whereIn('state', ['queued', 'running', 'transferring']);
    }
}
