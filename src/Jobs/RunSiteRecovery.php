<?php

namespace MM\Aeris\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Services\SiteRecoveries;
use MM\Aeris\Support\Copy;
use RuntimeException;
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
    public function __construct(public string $recoveryId) {}

    /**
     * Advance one bounded transfer or worker operation per queue attempt.
     *
     * @param  SiteRecoveries  $recoveries  Recovery gateway.
     * @return void
     */
    public function handle(SiteRecoveries $recoveries): void
    {
        $recovery = SiteRecovery::find($this->recoveryId);
        if ($recovery === null || ! in_array($recovery->state, ['queued', 'running'], true)) {
            return;
        }
        try {
            $recovery = $recoveries->reconcile($recovery);
        } catch (Throwable $exception) {
            $recovery->update(['error' => $exception instanceof RuntimeException ? $exception->getMessage()
                : Copy::text('messages.run-site-recovery.the-operation-could-not-continue-we-will-56fc56f')]);
            throw $exception;
        }
        if (in_array($recovery->state, ['queued', 'running'], true)) {
            $recovery->update(['error' => null]);
        }
        if (in_array($recovery->state, ['queued', 'running'], true) && $recovery->phase !== 'awaiting_routing') {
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
        SiteRecovery::whereKey($this->recoveryId)->whereIn('state', ['queued', 'running'])
            ->update(['state' => 'unknown', 'error' => Copy::text('messages.run-site-recovery.we-could-not-confirm-the-outcome-contact-df1d25f')]);
    }
}
