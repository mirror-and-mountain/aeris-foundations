<?php

namespace MM\Aeris\Jobs;

use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\AerisWorker;
use MM\Aeris\Services\EnvironmentStatusMonitor;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Throwable;

class CheckEnvironmentStatus implements ShouldQueue
{
    use Queueable;

    public int $timeout = 20;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /**
     * Queue only an environment ID and a short-lived lease.
     *
     * @param  int  $environmentId  Environment identifier.
     * @param  string  $lease  Unique reservation token.
     * @return void
     */
    public function __construct(public int $environmentId, public string $lease) {}

    /**
     * Observe the worker outside locks and fence the result against concurrent changes.
     *
     * @return void
     */
    public function handle(): void
    {
        $claimed = false;
        try {
            $claimed = (bool) SiteEnvironment::whereKey($this->environmentId)->where('status_check_lease', $this->lease)
                ->where('status_check_expires_at', '>', now())->whereNull('status_check_started_at')
                ->update(['status_check_started_at' => now()]);
            if (! $claimed) {
                $this->releaseLease(expiredOnly: true);

                return;
            }
            $snapshot = SiteEnvironment::with('site.rootEnvironment')->find($this->environmentId);
            if ($snapshot === null || $snapshot->status_check_lease !== $this->lease || $snapshot->status_check_expires_at?->isFuture() !== true
                || ! $snapshot->worker_claim_confirmed || $snapshot->worker_deletion_pending || $snapshot->worker_action_pending !== null
                || $snapshot->worker_connection_id === null || $snapshot->worker_site_slug === null || $snapshot->url === null || $snapshot->port === null) {
                return;
            }
            $root = $snapshot->site?->rootEnvironment;
            $connection = WorkerConnection::find($snapshot->worker_connection_id);
            if ($connection === null || $root === null || ! $root->worker_claim_confirmed
                || $root->worker_connection_id !== $snapshot->worker_connection_id) {
                throw new RuntimeException(Copy::text('messages.check-environment-status.environment-worker-placement-could-not-be-verified-27710e2'));
            }
            $result = null;
            try {
                $result = AerisWorker::forConnection($connection)->getSite($snapshot->worker_site_slug);
                if ($result['url'] !== $snapshot->url || $result['port'] !== $snapshot->port) {
                    throw new RuntimeException(Copy::text('messages.check-environment-status.worker-returned-an-unexpected-environment-address-or-e727b0f'));
                }
            } catch (RuntimeException $exception) {
                report(new RuntimeException('Environment '.$this->environmentId.' status check failed ('.class_basename($exception).'). Inspect worker connectivity and environment identity.'));
                $result = null;
            }
            DB::connection()->transaction(function () use ($snapshot, $connection, $root, $result): void {
                $currentWorker = WorkerConnection::whereKey($connection->id)->lockForUpdate()->first();
                if ($currentWorker === null) {
                    return;
                }
                foreach (['url', 'token', 'tls_identity'] as $field) {
                    if ($currentWorker->getRawOriginal($field) !== $connection->getRawOriginal($field)) {
                        return;
                    }
                }
                DB::transaction(function () use ($snapshot, $root, $result): void {
                    $currentRoot = SiteEnvironment::whereKey($root->id)->lockForUpdate()->first();
                    $current = SiteEnvironment::whereKey($this->environmentId)->lockForUpdate()->first();
                    if ($current === null || $currentRoot === null || $current->status_check_lease !== $this->lease
                        || $current->status_check_expires_at?->isFuture() !== true || ! $current->worker_claim_confirmed
                        || $current->worker_deletion_pending || $current->worker_action_pending !== null
                        || ! $currentRoot->worker_claim_confirmed || $currentRoot->worker_connection_id !== $snapshot->worker_connection_id) {
                        return;
                    }
                    foreach (['status_revision', 'worker_connection_id', 'worker_site_slug', 'url', 'port'] as $field) {
                        if ($current->getRawOriginal($field) !== $snapshot->getRawOriginal($field)) {
                            return;
                        }
                    }
                    $current->update($result === null
                        ? ['status_checked_at' => now(), 'status_check_error' => Copy::text('messages.runtime.environment-status-unavailable')]
                        : ['status_checked_at' => now(), 'status_check_error' => null, 'status' => $result['status'],
                            'error' => $result['error'], 'status_revision' => $current->status_revision + 1]);
                });
            });
        } catch (Exception $exception) {
            $this->failed($exception);
        } finally {
            if ($claimed) {
                $this->releaseLease();
            }
        }
    }

    /**
     * Report failures without logging credentials or remote exception details.
     *
     * @param  Throwable|null  $exception  Original failure.
     * @return void
     */
    public function failed(#[\SensitiveParameter] ?Throwable $exception): void
    {
        report(new RuntimeException('Environment '.$this->environmentId.' monitoring failed ('.($exception ? class_basename($exception) : 'queue failure').'). Check database, queue and worker configuration.'));
        $this->releaseLease();
    }

    /**
     * Release only this job's lease.
     *
     * @param  bool  $expiredOnly  Preserve an active lease held by another delivery.
     * @return void
     */
    private function releaseLease(bool $expiredOnly = false): void
    {
        $query = SiteEnvironment::whereKey($this->environmentId)->where('status_check_lease', $this->lease);
        if ($expiredOnly) {
            $query->where('status_check_expires_at', '<=', now());
        }
        $query->update(['status_check_lease' => null, 'status_check_expires_at' => null,
            'status_check_started_at' => null, 'status_check_due_at' => now()->addSeconds(EnvironmentStatusMonitor::interval())]);
    }
}
