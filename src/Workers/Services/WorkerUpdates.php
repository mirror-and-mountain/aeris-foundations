<?php

namespace MM\Aeris\Workers\Services;

use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Exceptions\WorkerUpdateRejected;
use MM\Aeris\Workers\Models\WorkerConnection;
use RuntimeException;

class WorkerUpdates
{
    private const OBSERVED_FIELDS = ['installed_version', 'updates_supported', 'updates_unavailable_reason', 'connection_status', 'checked_at', 'last_seen_at', 'connection_error', 'update_state', 'update_version', 'update_checked_at', 'update_error', 'resource_status', 'pool_runtime_ready', 'pool_runtime_checked_at'];

    /**
     * Observe one worker with bounded API requests, including runtime checks for pool members.
     *
     * @param  WorkerConnection  $worker  Locked connection whose identity is checked.
     * @return bool Whether running identity was reachable.
     */
    public function refresh(WorkerConnection $worker): bool
    {
        $changes = $this->observe($worker);
        $worker->fill($changes)->saveOrFail();

        return $worker->connection_status === 'online';
    }

    /**
     * Observe a snapshot without writing, so queued results can be fenced.
     *
     * @param  WorkerConnection  $worker  Current credentials and update-state snapshot.
     * @return array<string, mixed> Only dirty observed model values, cast for reassignment rather than storage.
     */
    public function observe(WorkerConnection $worker): array
    {
        $worker = clone $worker;
        $api = AerisWorker::forConnection($worker);
        try {
            $identity = $api->identity();
        } catch (RuntimeException $exception) {
            $worker->fill(['connection_status' => 'offline', 'checked_at' => now(), 'connection_error' => $exception->getMessage()]);
            if (in_array($worker->update_state, ['accepted', 'running', 'uncertain'], true)) {
                $worker->update_state = 'uncertain';
                $worker->update_error = Copy::text('messages.shared.runtime.update-restart-unavailable');
            }

            return $worker->only(array_intersect(array_keys($worker->getDirty()), self::OBSERVED_FIELDS));
        }
        $worker->fill(['installed_version' => $identity['version'], 'updates_supported' => $identity['updates_supported'], 'updates_unavailable_reason' => $identity['updates_unavailable_reason'],
            'connection_status' => 'online', 'checked_at' => now(), 'last_seen_at' => now(), 'connection_error' => null, 'resource_status' => $identity['resources']]);
        if ($worker->worker_pool_id !== null) {
            try {
                $worker->pool_runtime_ready = $api->runtimeDefault(5) !== null;
            } catch (RuntimeException $exception) {
                report($exception);
                $worker->pool_runtime_ready = false;
            }
            $worker->pool_runtime_checked_at = now();
        }
        if ($identity['updates_supported']) {
            try {
                $status = $api->updateStatus();
                $target = $worker->update_version;
                $pending = in_array($worker->update_state, ['accepted', 'running', 'uncertain'], true);
                if ($status['version'] === null && in_array($status['state'], ['accepted', 'running', 'succeeded'], true)) {
                    $worker->fill(['update_state' => 'uncertain', 'update_error' => Copy::text('messages.workers.updates.worker-update-status-has-no-target-version')]);
                } elseif ($pending && $status['version'] !== $target && $status['state'] !== 'idle') {
                    $worker->fill(['update_state' => 'uncertain', 'update_error' => Copy::text('messages.workers.updates.worker-update-target-differs-from-the-portal')]);
                } elseif ($status['state'] === 'succeeded' && $identity['version'] !== $status['version']) {
                    $worker->fill(['update_state' => 'uncertain', 'update_error' => Copy::text('messages.workers.updates.update-status-reports-success-but-the-running')]);
                } elseif ($pending && $status['state'] === 'idle') {
                    $worker->fill(['update_state' => 'uncertain', 'update_error' => Copy::text('messages.workers.updates.worker-reports-idle-requested-update-outcome-is')]);
                } else {
                    $worker->fill(['update_state' => $status['state'], 'update_version' => $status['version'],
                        'update_error' => $status['state'] === 'failed' ? Copy::text('messages.workers.updates.worker-update-failed-inspect-worker-logs-before') : $status['error']]);
                }
                $worker->update_checked_at = now();
            } catch (RuntimeException) {
                $worker->fill(['update_state' => 'uncertain', 'update_error' => Copy::text('messages.workers.updates.update-status-could-not-be-verified-refresh')]);
            }
        }

        return $worker->only(array_intersect(array_keys($worker->getDirty()), self::OBSERVED_FIELDS));
    }

    /**
     * Validate a newer published tag and record acceptance separately from success.
     *
     * @param  WorkerConnection  $worker  Row-locked worker connection.
     * @param  string  $version  Explicitly confirmed target.
     * @param  WorkerReleases  $releases  Fixed-source discovery service.
     * @return string Safe operator outcome.
     */
    public function start(WorkerConnection $worker, string $version, WorkerReleases $releases): string
    {
        if (! $this->refresh($worker) || ! $worker->updates_supported || $worker->installed_version === null) {
            throw new RuntimeException(Copy::text('messages.workers.updates.a-reachable-worker-with-a-valid-running'));
        }
        if (! in_array($worker->update_state, ['idle', 'succeeded', 'failed', 'rejected'], true)) {
            throw new RuntimeException(Copy::text('messages.workers.updates.an-update-is-active-or-its-outcome'));
        }
        $discovery = $releases->tags();
        if (! in_array($version, $discovery['tags'], true) || ! WorkerVersion::upgrade($version, $worker->installed_version)) {
            throw new RuntimeException(Copy::text('messages.workers.updates.choose-a-newer-published-github-tag-on'));
        }
        $worker->fill(['update_state' => 'uncertain', 'update_version' => $version, 'update_error' => null, 'update_checked_at' => now()])->saveOrFail();
        try {
            AerisWorker::forConnection($worker)->requestUpdate($version);
        } catch (WorkerUpdateRejected $exception) {
            $worker->fill(['update_state' => 'rejected', 'update_error' => $exception->getMessage()])->saveOrFail();
            throw $exception;
        } catch (RuntimeException) {
            $worker->update_error = Copy::text('messages.shared.runtime.update-acceptance-uncertain');
            $worker->saveOrFail();

            return $worker->update_error;
        }
        $worker->update_state = 'accepted';
        $worker->saveOrFail();

        return Copy::text('messages.shared.runtime.update-accepted');
    }
}
