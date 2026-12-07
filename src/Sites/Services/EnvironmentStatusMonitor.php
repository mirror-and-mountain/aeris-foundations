<?php

namespace MM\Aeris\Sites\Services;

use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use MM\Aeris\Sites\Jobs\CheckEnvironmentStatus;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use RuntimeException;

class EnvironmentStatusMonitor
{
    /**
     * Restrict monitoring to confirmed environments with no pending mutation.
     *
     * @param  Builder<SiteEnvironment>  $query  Environment query.
     * @return Builder<SiteEnvironment> Eligible environments.
     */
    public function eligible(Builder $query): Builder
    {
        return $query->where('worker_claim_confirmed', true)->where('worker_deletion_pending', false)
            ->whereNull('worker_action_pending')->whereNotNull('worker_connection_id')
            ->whereNotNull('worker_site_slug')->whereNotNull('url')->whereNotNull('port');
    }

    /**
     * Queue a bounded set of due checks on the shared monitoring queue.
     *
     * @return int Number of checks queued.
     */
    public function dispatchDue(): int
    {
        if (! config('aeris.worker_status_enabled', true)) {
            return 0;
        }
        $connection = config('aeris.worker_status_queue_connection', 'database');
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 20) {
            throw new LogicException(Copy::text('messages.sites.environments.monitoring.environment-monitoring-requires-a-durable-database-redis'));
        }
        $lock = Cache::lock('aeris.environment-status-dispatch', 55);
        if (! $lock->get()) {
            return 0;
        }
        try {
            $queue = config('aeris.worker_status_queue') ?: config('queue.connections.'.$connection.'.queue', 'default');
            $capacity = max(1, min(200, (int) config('aeris.worker_status_max_pending', 20)));
            $slots = min(
                max(0, $capacity - Queue::connection($connection)->size($queue)),
                max(0, $capacity - SiteEnvironment::whereNotNull('status_check_lease')->where('status_check_expires_at', '>', now())->count()),
                max(1, min(100, (int) config('aeris.worker_status_batch_size', 10))),
            );
            if ($slots === 0) {
                return 0;
            }
            $due = $this->eligible(SiteEnvironment::query())
                ->where(fn ($query) => $query->whereNull('status_check_due_at')->orWhere('status_check_due_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('status_check_lease')->orWhere('status_check_expires_at', '<=', now()))
                ->orderBy('status_check_due_at')->orderBy('id')->limit($slots)->pluck('id');
            $dispatched = 0;
            foreach ($due as $id) {
                $lease = (string) Str::uuid();
                $claimed = $this->eligible(SiteEnvironment::whereKey($id))
                    ->where(fn ($query) => $query->whereNull('status_check_lease')->orWhere('status_check_expires_at', '<=', now()))
                    ->where(fn ($query) => $query->whereNull('status_check_due_at')->orWhere('status_check_due_at', '<=', now()))
                    ->update(['status_check_lease' => $lease, 'status_check_expires_at' => now()->addMinutes(5), 'status_check_started_at' => null]);
                if (! $claimed) {
                    continue;
                }
                try {
                    Bus::dispatch((new CheckEnvironmentStatus($id, $lease))->onConnection($connection)->onQueue($queue));
                    $dispatched++;
                } catch (Exception $exception) {
                    SiteEnvironment::whereKey($id)->where('status_check_lease', $lease)
                        ->update(['status_check_lease' => null, 'status_check_expires_at' => null, 'status_check_started_at' => null, 'status_check_due_at' => now()->addMinute()]);
                    report(new RuntimeException('Environment status check could not be queued ('.class_basename($exception).'). Check queue connectivity and migrations.'));
                    break;
                }
            }

            return $dispatched;
        } finally {
            $lock->release();
        }
    }

    /**
     * Return the bounded monitoring interval, with faster provisioning checks.
     *
     * @param  bool  $provisioning  Whether provisioning was confirmed in the last check.
     * @return int Delay in seconds.
     */
    public static function interval(bool $provisioning = false): int
    {
        return $provisioning ? 15 : max(30, min(300, (int) config('aeris.worker_status_interval', 60)));
    }
}
