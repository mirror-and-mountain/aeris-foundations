<?php

namespace MM\Aeris\Demos\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Demos\Services\DemoCleanup;

class RunDemoCleanup implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public int $backoff = 60;

    public int $uniqueFor = 600;

    /**
     * Queue only the durable demo identifier.
     *
     * @param  string  $demoId  Demo request UUID.
     * @return void
     */
    public function __construct(public string $demoId) {}

    /**
     * Identify the cleanup job for duplicate suppression.
     *
     * @return string The durable demo identifier.
     */
    public function uniqueId(): string
    {
        return $this->demoId;
    }

    /**
     * Attempt one cleanup pass; the scheduler retries incomplete work.
     *
     * @param  DemoCleanup  $cleanup  Fenced cleanup reconciler.
     * @return void
     */
    public function handle(DemoCleanup $cleanup): void
    {
        $demo = DemoRequest::find($this->demoId);
        if ($demo !== null) {
            $cleanup->advance($demo);
        }
    }
}
