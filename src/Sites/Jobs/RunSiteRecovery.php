<?php

namespace MM\Aeris\Sites\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Portal\Jobs\RecordsOperationAttempt;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\OperationProblems;
use MM\Aeris\Support\Problems\Problem;
use Throwable;

class RunSiteRecovery implements ShouldQueue
{
    use Queueable;

    public int $tries = 720;

    public int $timeout = 1050;

    public int $backoff = 15;

    /**
     * Queue a durable operation rather than credentials or archive contents.
     *
     * @param  string  $recoveryId  Recovery UUID.
     * @return void
     */
    public function __construct(public string $recoveryId, public int $generation = 0) {}

    /**
     * Record which queue consumer runs each attempt so emergency release can prove it has finished.
     *
     * @return array<int, object> Job middleware.
     */
    public function middleware(): array
    {
        return [new RecordsOperationAttempt('recovery', $this->recoveryId)];
    }

    /**
     * Advance one bounded transfer or worker operation per queue attempt.
     *
     * @param  SiteRecoveries  $recoveries  Recovery gateway.
     * @return void
     */
    public function handle(SiteRecoveries $recoveries): void
    {
        $recovery = SiteRecovery::find($this->recoveryId);
        if ($recovery === null || $recovery->operation_generation !== ($this->generation ?? 0)
            || ! in_array($recovery->state, ['queued', 'running'], true)) {
            return;
        }
        try {
            $recovery = $recoveries->reconcile($recovery);
        } catch (Throwable $exception) {
            if (OperationProblems::attempt($this->guarded($recovery), $recovery, $exception)) {
                throw $exception;
            }

            return;
        }
        if (in_array($recovery->state, ['queued', 'running'], true)) {
            OperationProblems::clear($this->guarded($recovery));
        }
        if (in_array($recovery->state, ['queued', 'running'], true) && ! in_array($recovery->phase, ['awaiting_routing', 'awaiting_credentials'], true)) {
            $this->release(10);
        }
    }

    /**
     * Keep reservations fenced when the destination or routing outcome is uncertain.
     *
     * @param  Throwable|null  $exception  Monitoring failure.
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        DB::transaction(function (): void {
            $changed = SiteRecovery::whereKey($this->recoveryId)->where('operation_generation', $this->generation ?? 0)->whereIn('state', ['queued', 'running'])
                ->update(['state' => 'unknown', 'error' => Copy::text('messages.sites.recovery.jobs.we-could-not-confirm-the-outcome-contact'),
                    'error_code' => Problem::OutcomeUnconfirmed->value]);
            if ($changed && ($recovery = SiteRecovery::find($this->recoveryId))) {
                OperationTelemetry::model($recovery, 'monitoring_failed');
                app(AlertEvents::class)->operation($recovery);
            }
        });
    }

    /**
     * Scope a query to this job's still-active recovery generation.
     *
     * @param  SiteRecovery  $recovery  Recovery being advanced.
     * @return Builder Guarded query.
     */
    private function guarded(SiteRecovery $recovery): Builder
    {
        return SiteRecovery::whereKey($recovery->id)->where('operation_generation', $recovery->operation_generation)
            ->whereIn('state', ['queued', 'running']);
    }
}
