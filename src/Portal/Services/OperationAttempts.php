<?php

namespace MM\Aeris\Portal\Services;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Records which queue consumer ran each attempt of a long-running operation, so Aeris can later prove
 * that no portal process is still acting on it.
 */
class OperationAttempts
{
    /**
     * Run one attempt while recording the consumer that executes it.
     *
     * @param  string  $type  Operation family, such as recovery, sync, backup or runtime.
     * @param  string  $id  Operation identifier.
     * @param  Closure  $attempt  Work to run.
     * @return mixed Attempt result.
     */
    public function run(string $type, string $id, Closure $attempt): mixed
    {
        $attemptId = DB::table('operation_attempts')->insertGetId([
            'operation_type' => $type, 'operation_id' => $id,
            'worker_id' => app(QueueWorkerHealth::class)->workerId(), 'started_at' => now(),
        ]);
        try {
            return $attempt();
        } finally {
            DB::table('operation_attempts')->where('id', $attemptId)->update(['finished_at' => now()]);
        }
    }

    /**
     * List attempts that may still be running in a portal process.
     *
     * @param  array<int, array{0: string, 1: string}>  $operations  Operation type and identifier pairs.
     * @return Collection<int, object> Unproven attempts with worker_id and started_at.
     */
    public function unproven(array $operations): Collection
    {
        if ($operations === []) {
            return collect();
        }
        $health = app(QueueWorkerHealth::class);

        return DB::table('operation_attempts')->whereNull('finished_at')
            ->where(function ($query) use ($operations): void {
                foreach ($operations as [$type, $id]) {
                    $query->orWhere(fn ($match) => $match->where('operation_type', $type)->where('operation_id', $id));
                }
            })->get()->reject(fn ($attempt) => $attempt->worker_id !== null
                && $health->movedOn($attempt->worker_id, CarbonImmutable::parse($attempt->started_at)))->values();
    }

    /**
     * Close attempts an operator confirmed are no longer running, after the queue workers were restarted.
     *
     * @param  array<int, array{0: string, 1: string}>  $operations  Operation type and identifier pairs.
     * @return void
     */
    public function abandon(array $operations): void
    {
        foreach ($operations as [$type, $id]) {
            DB::table('operation_attempts')->where('operation_type', $type)->where('operation_id', $id)
                ->whereNull('finished_at')->update(['finished_at' => now()]);
        }
    }

    /**
     * Remove finished attempt history older than a week.
     *
     * @return void
     */
    public function prune(): void
    {
        DB::table('operation_attempts')->whereNotNull('finished_at')->where('finished_at', '<', now()->subWeek())->delete();
    }
}
