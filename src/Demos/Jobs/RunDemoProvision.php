<?php

namespace MM\Aeris\Demos\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Demos\Services\DemoProvisioning;
use Throwable;

class RunDemoProvision implements ShouldQueue
{
    use Queueable;

    public int $tries = 720;

    public int $timeout = 1050;

    public int $backoff = 15;

    /**
     * Queue only the durable request identifier, never credentials.
     *
     * @param  string  $demoId  Demo request UUID.
     * @return void
     */
    public function __construct(public string $demoId) {}

    /**
     * Reconcile until the worker and routing reach a terminal state.
     *
     * @param  DemoProvisioning  $provisioning  Durable provisioning gateway.
     * @return void
     */
    public function handle(DemoProvisioning $provisioning): void
    {
        $demo = DemoRequest::find($this->demoId);
        if ($demo === null || ! in_array($demo->state, ['queued', 'running'], true)) {
            return;
        }
        $demo = $provisioning->advance($demo);
        if (in_array($demo->state, ['queued', 'running'], true)) {
            $this->release(10);
        }
    }

    /**
     * Keep reservations fenced if the outcome cannot be reconciled.
     *
     * @param  Throwable|null  $exception  Queue failure.
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        DemoRequest::whereKey($this->demoId)->whereIn('state', ['queued', 'running'])
            ->update(['state' => 'unknown', 'error' => 'Demo provisioning could not be confirmed; inspect the worker before cleanup.']);
    }
}
