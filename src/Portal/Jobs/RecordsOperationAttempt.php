<?php

namespace MM\Aeris\Portal\Jobs;

use Closure;
use MM\Aeris\Portal\Services\OperationAttempts;

/**
 * Job middleware that records each attempt of an operation against the consumer running it.
 */
class RecordsOperationAttempt
{
    /**
     * Configure the operation the wrapped job acts on.
     *
     * @param  string  $type  Operation family.
     * @param  string  $id  Operation identifier.
     * @return void
     */
    public function __construct(private string $type, private string $id) {}

    /**
     * Run the job inside a recorded attempt.
     *
     * @param  object  $job  Queued job.
     * @param  Closure  $next  Remaining pipeline.
     * @return mixed Pipeline result.
     */
    public function handle(object $job, Closure $next): mixed
    {
        return app(OperationAttempts::class)->run($this->type, $this->id, fn () => $next($job));
    }
}
