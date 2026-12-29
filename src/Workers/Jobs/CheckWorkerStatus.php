<?php

namespace MM\Aeris\Workers\Jobs;

use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\WorkerStatusMonitor;
use MM\Aeris\Workers\Services\WorkerUpdates;
use RuntimeException;
use Throwable;

class CheckWorkerStatus implements ShouldQueue
{
    use Queueable;

    public int $timeout = 20;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /**
     * Queue only an ID and expiring reservation, never a worker or credentials.
     *
     * @param  int  $workerId  Registered worker identifier.
     * @param  string  $lease  Unique reservation token.
     * @return void
     */
    public function __construct(public int $workerId, public string $lease) {}

    /**
     * Perform network I/O outside locks and commit only against the same snapshot.
     *
     * @param  WorkerUpdates  $updates  Bounded authenticated observation service.
     * @return void
     */
    public function handle(WorkerUpdates $updates): void
    {
        $claimed = false;
        try {
            $claimed = (bool) WorkerConnection::whereKey($this->workerId)->where('status_check_lease', $this->lease)
                ->where('status_check_expires_at', '>', now())->whereNull('status_check_started_at')
                ->update(['status_check_started_at' => now()]);
            if (! $claimed) {
                $this->releaseLease(expiredOnly: true);

                return;
            }
            $snapshot = WorkerConnection::find($this->workerId);
            if ($snapshot === null || $snapshot->status_check_lease !== $this->lease || $snapshot->status_check_expires_at?->isFuture() !== true) {
                return;
            }
            $changes = $updates->observe($snapshot);
            $saved = DB::transaction(function () use ($snapshot, $changes): ?WorkerConnection {
                $worker = WorkerConnection::whereKey($this->workerId)->lockForUpdate()->first();
                if ($worker === null || $worker->status_check_lease !== $this->lease || $worker->status_check_expires_at?->isFuture() !== true) {
                    return null;
                }
                foreach (['status_fence', 'url', 'token', 'tls_identity', 'update_state', 'update_version', 'checked_at', 'update_checked_at', 'installed_version'] as $field) {
                    if ($worker->getRawOriginal($field) !== $snapshot->getRawOriginal($field)) {
                        return null;
                    }
                }
                $worker->fill($changes)->saveOrFail();

                return $worker;
            });
            if ($saved !== null) {
                PrepareProvisionedWorker::dispatchIfNeeded($saved);
                app(AlertEvents::class)->workerProvisioned($saved);
            }
        } catch (Exception $exception) {
            $this->failed($exception);
        } finally {
            if ($claimed) {
                $this->releaseLease();
            }
        }
    }

    /**
     * Release killed/failed checks without logging exception messages or secrets.
     *
     * @param  Throwable|null  $exception  Original failure, never chained or reported.
     * @return void
     */
    public function failed(#[\SensitiveParameter] ?Throwable $exception): void
    {
        report(new RuntimeException('Worker '.$this->workerId.' monitoring failed ('.($exception ? class_basename($exception) : 'queue failure').'). Check database, queue and private TLS-file storage.'));
        $this->releaseLease();
    }

    /**
     * Release only this job's lease; a newer reservation must remain untouched.
     *
     * @param  bool  $expiredOnly  Do not release a duplicate job's active reservation.
     * @return void
     */
    private function releaseLease(bool $expiredOnly = false): void
    {
        $worker = WorkerConnection::find($this->workerId);
        if ($worker !== null && $worker->status_check_lease === $this->lease
            && (! $expiredOnly || $worker->status_check_expires_at?->isPast() === true)) {
            WorkerConnection::whereKey($this->workerId)->where('status_check_lease', $this->lease)->update([
                'status_check_lease' => null, 'status_check_expires_at' => null, 'status_check_started_at' => null,
                'status_check_due_at' => now()->addSeconds(WorkerStatusMonitor::interval($worker)),
            ]);
        }
    }
}
