<?php

namespace MM\Aeris\Sites\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MM\Aeris\Portal\Jobs\RecordsOperationAttempt;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Services\RuntimeUpgrades;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\OperationProblems;
use MM\Aeris\Support\Problems\Problem;
use Throwable;

class RunRuntimeUpgrade implements ShouldQueue
{
    use Queueable;

    public int $tries = 360;

    public int $timeout = 240;

    public int $backoff = 15;

    /**
     * Retain only durable operation and actor identifiers.
     *
     * @param  string  $runId  Approved runtime operation.
     * @param  int  $userId  Original actor.
     * @return void
     */
    public function __construct(public string $runId, public int $userId) {}

    /**
     * Record which queue consumer runs each attempt so emergency release can prove it has finished.
     *
     * @return array<int, object> Job middleware.
     */
    public function middleware(): array
    {
        return [new RecordsOperationAttempt('runtime', $this->runId)];
    }

    /**
     * Submit once, then poll without replaying an uncertain worker mutation.
     *
     * @param  RuntimeUpgrades  $upgrades  Runtime coordinator.
     * @return void
     */
    public function handle(RuntimeUpgrades $upgrades): void
    {
        $run = RuntimeUpgradeRun::find($this->runId);
        if ($run === null) {
            Log::info('Runtime monitoring cancelled because its site was deleted.', ['run_id' => $this->runId]);

            return;
        }
        if (! in_array($run->state, ['reserved', 'submitted', 'queued', 'running', 'unknown', 'settled'], true)
            || $run->site_id === null) {
            return;
        }
        try {
            $authorize = $upgrades->authorizeActor($this->userId, $run->organization_id);
            if ($run->state === 'reserved') {
                $run = $upgrades->start($run, $authorize);
                if ($run->state === 'reserved') {
                    return;
                }
            } else {
                $run = $upgrades->reconcile($run, $authorize);
            }
        } catch (Throwable $exception) {
            OperationProblems::record(RuntimeUpgradeRun::whereKey($run->id)
                ->whereIn('state', ['reserved', 'submitted', 'queued', 'running', 'unknown']), $exception);
            throw $exception;
        }
        if ($run->error_code !== null && in_array($run->state, ['submitted', 'queued', 'running'], true)) {
            OperationProblems::clear(RuntimeUpgradeRun::whereKey($run->id)->whereIn('state', ['submitted', 'queued', 'running']));
        }
        if (in_array($run->state, ['submitted', 'queued', 'running', 'unknown'], true)) {
            $this->release(10);
        }
    }

    /**
     * Preserve the reservation when monitoring cannot confirm the worker outcome.
     *
     * @param  Throwable|null  $exception  Exhausted queue failure.
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        report($exception ?? new \RuntimeException('Runtime monitoring could not complete.'));
        DB::transaction(function (): void {
            $changed = RuntimeUpgradeRun::whereKey($this->runId)->where('state', 'reserved')
                ->update(['error' => Copy::text('messages.workers.runtime.upgrade-preflight-failed'), 'error_code' => Problem::OperationFailed->value]);
            $changed += RuntimeUpgradeRun::whereKey($this->runId)->whereIn('state', ['submitted', 'queued', 'running', 'unknown'])
                ->update(['state' => 'unknown', 'phase' => 'unconfirmed',
                    'error' => Copy::text('messages.workers.runtime.upgrade-unconfirmed'), 'error_code' => Problem::OutcomeUnconfirmed->value]);
            if ($changed && ($run = RuntimeUpgradeRun::find($this->runId))) {
                OperationTelemetry::model($run, 'monitoring_failed');
            }
        });
    }
}
