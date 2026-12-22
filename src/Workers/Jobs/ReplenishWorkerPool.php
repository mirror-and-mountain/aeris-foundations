<?php

namespace MM\Aeris\Workers\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureActions;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\InfrastructureProvisioning;
use MM\Aeris\Workers\Services\WorkerPools;
use RuntimeException;

class ReplenishWorkerPool implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Carry only the identifier of the pool that supplied the capacity.
     *
     * @param  int  $poolId  Pool to recheck.
     * @return void
     */
    public function __construct(public int $poolId) {}

    /**
     * Schedule a check only once the site or order claim is durable.
     *
     * @param  int|null  $poolId  Pool serving the site or order, if any.
     * @return void
     */
    public static function afterClaim(?int $poolId): void
    {
        if ($poolId === null || ! app(WorkerPools::class)->enabled()
            || WorkerPool::whereKey($poolId)->where('enabled', true)->value('automatic_profile_id') === null) {
            return;
        }
        DB::afterCommit(function () use ($poolId): void {
            $connection = config('aeris.worker_bundle_queue_connection', 'database');
            try {
                if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)) {
                    throw new RuntimeException('Automatic provisioning requires a durable database or Redis queue.');
                }
                Bus::dispatch((new self($poolId))->onConnection($connection)->onQueue('worker-bundles'));
            } catch (RuntimeException $exception) {
                report($exception);
            }
        });
    }

    /**
     * Recheck every automatically provisioned pool, catching capacity used outside a claim.
     *
     * @return void
     */
    public static function checkAll(): void
    {
        if (! app(WorkerPools::class)->enabled()) {
            return;
        }
        foreach (WorkerPool::where('enabled', true)->whereNotNull('automatic_profile_id')->pluck('id') as $poolId) {
            self::afterClaim($poolId);
        }
    }

    /**
     * Recheck the policy and journal any dispatch before contacting GitHub.
     *
     * @param  InfrastructureProvisioning  $provisioning  Shared manual and automatic dispatcher.
     * @param  InfrastructureActions  $github  GitHub App provisioning client.
     * @return void
     */
    public function handle(InfrastructureProvisioning $provisioning, InfrastructureActions $github): void
    {
        try {
            $provisioning->dispatch($this->poolId, $github, 'provision');
        } catch (ValidationException $exception) {
            throw new RuntimeException('Automatic provisioning for pool '.$this->poolId.' could not proceed: '.implode(' ', $exception->validator->errors()->all()), previous: $exception);
        }
    }
}
