<?php

namespace MM\Aeris\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Services\SiteEnvironmentSync;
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
    public function __construct(public string $runId) {}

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
        if (! in_array($run->state, ['queued', 'running'], true)) {
            return;
        }
        try {
            $run = $sync->reconcile($run);
        } catch (Throwable $exception) {
            $run->update(['error' => $exception instanceof RuntimeException ? $exception->getMessage()
                : Copy::text('messages.run-site-environment-sync.synchronization-could-not-continue-we-will-retry-1ccbbc2')]);
            throw $exception;
        }
        if (in_array($run->state, ['queued', 'running'], true)) {
            $run->update(['error' => null]);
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
        SiteSyncRun::whereKey($this->runId)->whereIn('state', ['queued', 'running'])->update([
            'state' => 'unknown', 'error' => Copy::text('messages.run-site-environment-sync.portal-monitoring-could-not-confirm-the-worker-74a1f34'),
        ]);
    }
}
