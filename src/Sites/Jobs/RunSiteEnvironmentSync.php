<?php

namespace MM\Aeris\Sites\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\SiteEnvironmentSync;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Throwable;

class RunSiteEnvironmentSync implements ShouldQueue
{
    use Queueable;

    public int $tries = 360;

    public int $timeout = 1050;

    public int $backoff = 15;

    /**
     * Queue only a durable identifier, never private SSH material.
     *
     * @param  string  $runId  The approved operation UUID.
     * @return void
     */
    public function __construct(public string $runId, public int $generation = 0) {}

    /**
     * Monitor the idempotent native operation until both data and SSH state are resolved.
     *
     * @param  SiteEnvironmentSync  $sync  The worker synchronization gateway.
     * @return void
     */
    public function handle(SiteEnvironmentSync $sync): void
    {
        $run = SiteSyncRun::find($this->runId);
        if ($run === null) {
            Log::info('Sync monitoring cancelled because its site was deleted.', ['run_id' => $this->runId]);

            return;
        }
        if ($run->operation_generation !== ($this->generation ?? 0) || ! in_array($run->state, ['queued', 'running'], true)) {
            return;
        }
        try {
            $run = $sync->reconcile($run);
        } catch (Throwable $exception) {
            $changed = SiteSyncRun::whereKey($run->id)->where('operation_generation', $run->operation_generation)
                ->whereIn('state', ['queued', 'running'])->update(['error' => $exception instanceof RuntimeException ? $exception->getMessage()
                : Copy::text('messages.sites.synchronization.jobs.synchronization-could-not-continue-we-will-retry')]);
            if ($changed) {
                OperationTelemetry::model($run, 'monitoring_failed');
            }
            throw $exception;
        }
        if (in_array($run->state, ['queued', 'running'], true)) {
            SiteSyncRun::whereKey($run->id)->where('operation_generation', $run->operation_generation)
                ->whereIn('state', ['queued', 'running'])->update(['error' => null]);
            $this->release(10);
        }
    }

    /**
     * Preserve uncertainty rather than claiming that a remote operation failed safely.
     *
     * @param  Throwable|null  $exception  The exhausted monitoring failure.
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        DB::transaction(function (): void {
            $changed = SiteSyncRun::whereKey($this->runId)->where('operation_generation', $this->generation ?? 0)->whereIn('state', ['queued', 'running'])->update([
                'state' => 'unknown', 'error' => Copy::text('messages.sites.synchronization.jobs.portal-monitoring-could-not-confirm-the-worker'),
            ]);
            if ($changed && ($run = SiteSyncRun::find($this->runId))) {
                OperationTelemetry::model($run, 'monitoring_failed');
                app(AlertEvents::class)->operation($run);
            }
        });
    }
}
