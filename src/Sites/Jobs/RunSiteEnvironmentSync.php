<?php

namespace MM\Aeris\Sites\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Portal\Jobs\RecordsOperationAttempt;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\SiteEnvironmentSync;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\OperationProblems;
use MM\Aeris\Support\Problems\Problem;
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
     * Record which queue consumer runs each attempt so emergency release can prove it has finished.
     *
     * @return array<int, object> Job middleware.
     */
    public function middleware(): array
    {
        return [new RecordsOperationAttempt('sync', $this->runId)];
    }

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
            if (OperationProblems::attempt($this->guarded($run), $run, $exception)) {
                throw $exception;
            }

            return;
        }
        if (in_array($run->state, ['queued', 'running'], true)) {
            OperationProblems::clear($this->guarded($run));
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
                'error_code' => Problem::OutcomeUnconfirmed->value,
            ]);
            if ($changed && ($run = SiteSyncRun::find($this->runId))) {
                OperationTelemetry::model($run, 'monitoring_failed');
                app(AlertEvents::class)->operation($run);
            }
        });
    }

    /**
     * Scope a query to this job's still-active synchronization generation.
     *
     * @param  SiteSyncRun  $run  Synchronization being advanced.
     * @return Builder Guarded query.
     */
    private function guarded(SiteSyncRun $run): Builder
    {
        return SiteSyncRun::whereKey($run->id)->where('operation_generation', $run->operation_generation)
            ->whereIn('state', ['queued', 'running']);
    }
}
