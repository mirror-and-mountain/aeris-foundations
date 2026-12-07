<?php

namespace MM\Aeris\Alerts\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use MM\Aeris\Alerts\Services\AlertDeliveries;
use Throwable;

class SendAlert implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /**
     * Queue identifiers only; permissions and recipients are rechecked at send time.
     *
     * @param  string  $id  Outbox delivery UUID.
     * @param  string  $lease  Unique dispatch lease.
     * @return void
     */
    public function __construct(public string $id, public string $lease) {}

    /**
     * Deliver the currently leased message.
     *
     * @return void
     */
    public function handle(): void
    {
        app(AlertDeliveries::class)->send($this->id, $this->lease);
    }

    /**
     * Retain a visible failure and release this lease for bounded outbox retry.
     *
     * @param  Throwable|null  $exception  Queue or transport failure; never log message content.
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        app(AlertDeliveries::class)->failed($this->id, $this->lease);
    }
}
