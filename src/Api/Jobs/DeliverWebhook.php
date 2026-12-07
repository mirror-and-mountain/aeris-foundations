<?php

namespace MM\Aeris\Api\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use MM\Aeris\Api\Services\WebhookDeliveries;
use Throwable;

class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 20;

    public bool $failOnTimeout = true;

    /**
     * Queue identifiers only, never webhook secrets or customer payloads.
     *
     * @param  string  $deliveryId  The durable delivery UUID.
     * @param  string  $lease  The dispatch fence.
     * @return void
     */
    public function __construct(public string $deliveryId, public string $lease) {}

    /**
     * Run one bounded HTTP attempt.
     *
     * @param  WebhookDeliveries  $deliveries  The durable delivery service.
     * @return void
     */
    public function handle(WebhookDeliveries $deliveries): void
    {
        $deliveries->deliver($this->deliveryId, $this->lease);
    }

    /**
     * Release failed or timed-out jobs back to the durable retry schedule.
     *
     * @param  Throwable|null  $exception  The queue failure, whose contents are not logged.
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        app(WebhookDeliveries::class)->failed($this->deliveryId, $this->lease, 'Delivery job failed or timed out.');
    }
}
