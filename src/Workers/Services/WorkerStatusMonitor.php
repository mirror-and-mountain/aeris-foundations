<?php

namespace MM\Aeris\Workers\Services;

use Exception;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Jobs\CheckWorkerStatus;
use MM\Aeris\Workers\Models\WorkerConnection;
use RuntimeException;

class WorkerStatusMonitor
{
    /**
     * Dispatch a bounded batch, respecting shared queue depth and active leases.
     *
     * @return int Number of queued checks.
     */
    public function dispatchDue(): int
    {
        if (! config('aeris.worker_status_enabled', true)) {
            return 0;
        }
        $connection = config('aeris.worker_status_queue_connection', 'database');
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 20) {
            throw new LogicException(Copy::text('messages.workers.status.worker-monitoring-requires-a-durable-database-redis'));
        }
        $lock = Cache::lock('aeris.worker-status-dispatch', 55);
        if (! $lock->get()) {
            return 0;
        }
        try {
            $queue = config('aeris.worker_status_queue') ?: config('queue.connections.'.$connection.'.queue', 'default');
            $capacity = max(1, min(200, (int) config('aeris.worker_status_max_pending', 20)));
            $slots = min(
                max(0, $capacity - Queue::connection($connection)->size($queue)),
                max(0, $capacity - WorkerConnection::whereNotNull('status_check_lease')->where('status_check_expires_at', '>', now())->count()),
                max(1, min(100, (int) config('aeris.worker_status_batch_size', 10))),
            );
            if ($slots === 0) {
                return 0;
            }
            $due = WorkerConnection::query()
                ->where(fn ($query) => $query->whereNull('status_check_due_at')->orWhere('status_check_due_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('status_check_lease')->orWhere('status_check_expires_at', '<=', now()))
                ->orderBy('status_check_due_at')->orderBy('id')->limit($slots)->pluck('id');
            $dispatched = 0;
            foreach ($due as $id) {
                $lease = (string) Str::uuid();
                $claimed = WorkerConnection::whereKey($id)
                    ->where(fn ($query) => $query->whereNull('status_check_lease')->orWhere('status_check_expires_at', '<=', now()))
                    ->where(fn ($query) => $query->whereNull('status_check_due_at')->orWhere('status_check_due_at', '<=', now()))
                    ->update(['status_check_lease' => $lease, 'status_check_expires_at' => now()->addMinutes(5), 'status_check_started_at' => null]);
                if (! $claimed) {
                    continue;
                }
                try {
                    Bus::dispatch((new CheckWorkerStatus($id, $lease))->onConnection($connection)->onQueue($queue));
                    $dispatched++;
                } catch (Exception $exception) {
                    WorkerConnection::whereKey($id)->where('status_check_lease', $lease)
                        ->update(['status_check_lease' => null, 'status_check_expires_at' => null, 'status_check_started_at' => null, 'status_check_due_at' => now()->addMinute()]);
                    report(new RuntimeException('Worker status check could not be queued ('.class_basename($exception).'). Check queue connectivity and migrations.'));
                    break;
                }
            }

            return $dispatched;
        } finally {
            $lock->release();
        }
    }

    /**
     * Schedule active update checks sooner, retaining a bounded minimum interval.
     *
     * @param  WorkerConnection  $worker  Latest saved worker state.
     * @return int Delay in seconds.
     */
    public static function interval(WorkerConnection $worker): int
    {
        $normal = max(30, min(300, (int) config('aeris.worker_status_interval', 60)));

        return in_array($worker->update_state, ['accepted', 'running', 'uncertain'], true) ? 30 : $normal;
    }
}
