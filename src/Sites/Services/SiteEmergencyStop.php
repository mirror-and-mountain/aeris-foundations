<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Portal\Services\OperationAttempts;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\OperationProblems;
use MM\Aeris\Support\Problems\Problem;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Throwable;

class SiteEmergencyStop
{
    public function stop(Site $site): array
    {
        $targets = DB::transaction(function () use ($site): array {
            $current = Site::lockForUpdate()->findOrFail($site->id);
            if ($current->emergency_stop_requested_at !== null) {
                throw ValidationException::withMessages(['emergency_stop' => Copy::text('pages.shared.issues.emergency.already-stopped')])->status(409);
            }

            $activeBackupStates = ['queued', 'running', 'transferring', 'unknown'];
            $recoveryIds = SiteBackup::where('site_id', $site->id)->whereIn('state', $activeBackupStates)
                ->whereNotNull('site_recovery_id')->pluck('site_recovery_id');
            $recoveries = SiteRecovery::where('site_id', $site->id)
                ->where(fn ($query) => $query->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->orWhereIn('id', $recoveryIds))
                ->orderBy('id')->lockForUpdate()->get();
            $pendingSyncIds = SiteEnvironment::where('site_id', $site->id)->where('worker_action_pending', 'like', 'sync:%')
                ->pluck('worker_action_pending')->map(fn ($action) => substr($action, 5));
            $syncs = SiteSyncRun::where('site_id', $site->id)
                ->where(fn ($query) => $query->whereIn('state', ['queued', 'running', 'unknown'])->orWhereIn('id', $pendingSyncIds))
                ->orderBy('id')->lockForUpdate()->get();
            RuntimeUpgradeRun::where('site_id', $site->id)->where('state', 'reserved')
                ->orderBy('id')->lockForUpdate()->get()->each(fn ($run) => $run->update([
                    'state' => 'cancelled', 'phase' => 'cancelled by emergency stop',
                ]));
            SiteBackup::where('site_id', $site->id)->whereIn('state', $activeBackupStates)
                ->orderBy('id')->lockForUpdate()->get();
            $environments = SiteEnvironment::where('site_id', $site->id)->orderBy('id')->lockForUpdate()->get();

            $targets = [];
            $add = function ($workerId, $slug) use (&$targets): void {
                $workerId = (int) $workerId;
                $slug = is_string($slug) ? $slug : '';
                $targets[$workerId.':'.$slug] = ['worker_id' => $workerId, 'slug' => $slug,
                    'state' => 'pending', 'message' => Copy::text('pages.shared.issues.emergency.stop-pending')];
            };
            foreach ($environments as $environment) {
                $add($environment->worker_connection_id, $environment->worker_site_slug);
                $environment->update(['worker_action_pending' => $environment->worker_action_pending ?? 'emergency-stop',
                    'status_revision' => $environment->status_revision + 1]);
            }
            foreach ($recoveries as $recovery) {
                foreach ($recovery->environments as $entry) {
                    $add($entry['worker_id'] ?? null, $entry['slug'] ?? null);
                    $add($recovery->destination_worker_id, $entry['slug'] ?? null);
                }
                if (in_array($recovery->state, ['queued', 'running', 'unknown', 'failed'], true)) {
                    $recovery->update(['state' => 'unknown', 'operation_generation' => $recovery->operation_generation + 1,
                        'error' => Copy::text('pages.shared.issues.emergency.interrupted')]);
                } else {
                    $recovery->update(['operation_generation' => $recovery->operation_generation + 1]);
                }
            }
            foreach ($syncs as $run) {
                $run->update(['state' => 'unknown', 'cancel_requested' => true,
                    'operation_generation' => $run->operation_generation + 1,
                    'error' => Copy::text('pages.shared.issues.emergency.interrupted')]);
            }
            // Re-read after locking environments to include backups reserved concurrently.
            $backups = SiteBackup::where('site_id', $site->id)->whereIn('state', $activeBackupStates)
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($backups as $backup) {
                $add($backup->worker_connection_id, $backup->worker_site_slug);
                $backup->update(['state' => 'unknown', 'phase' => 'cancellation_requested',
                    'transfer_cancel_requested_at' => now(), 'error' => Copy::text('pages.shared.issues.emergency.interrupted')]);
            }
            $targets = array_values($targets);
            $current->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => $targets])->saveOrFail();

            return $targets;
        }, attempts: 3);

        return $this->requestStops($site, $targets);
    }

    public function retry(Site $site): array
    {
        $site = $site->fresh();
        abort_if($site->emergency_stop_requested_at === null, 409);

        return $this->requestStops($site, $site->emergency_stop_results ?? []);
    }

    /**
     * Refresh observations and confirm worker termination only from an inspection proof.
     *
     * @param  Site  $site  Fenced site.
     * @return array<int, array<string, mixed>> Current placement observations.
     */
    public function check(Site $site): array
    {
        $site = $site->fresh();
        abort_if($site->emergency_stop_requested_at === null, 409);
        $targets = $site->emergency_stop_results ?? [];
        foreach ($targets as $index => $target) {
            $targets[$index]['state'] = 'unconfirmed';
            $targets[$index]['message'] = Copy::text('pages.shared.issues.emergency.stop-unconfirmed');
            try {
                $connection = WorkerConnection::findOrFail($target['worker_id']);
                AerisWorker::forConnection($connection)->inspectEmergency($target['slug']);
                $targets[$index]['state'] = 'confirmed';
                $targets[$index]['message'] = Copy::text('pages.shared.issues.emergency.inspected');
                $observation = Copy::text('pages.shared.issues.emergency.inspected');
            } catch (Throwable $exception) {
                report($exception);
                $observation = Copy::text('pages.shared.issues.emergency.unreachable');
            }
            $targets[$index]['observation'] = $observation;
            $targets[$index]['checked_at'] = now()->toIso8601String();
            $this->saveTarget($site, $index, $targets[$index], observationOnly: true);
        }

        return $targets;
    }

    /**
     * Check every placement, retry unconfirmed stops, release, then settle stale environment blocks.
     *
     * @param  Site  $site  Fenced site.
     * @return array{released: bool, message: string} Confirmed release or the reason the block remains.
     */
    public function checkAndRelease(Site $site, bool $attested = false): array
    {
        $site = $site->fresh();
        if ($site->emergency_stop_requested_at === null) {
            return ['released' => false, 'message' => Copy::text('pages.shared.issues.emergency.not-stopped'), 'unproven' => 0];
        }
        $results = $site->emergency_stop_results ?? [];
        if (collect($results)->contains(fn ($target) => ($target['state'] ?? null) !== 'confirmed')) {
            $this->requestStops($site, $results);
        }
        $result = $this->release($site, $attested);
        if ($result['released']) {
            $unsettled = $this->settleEnvironments($site, $results);
            $result['message'] = $unsettled === 0
                ? Copy::text('pages.shared.issues.emergency.released')
                : Copy::text('pages.shared.issues.emergency.released-unsettled', ['count' => $unsettled]);
        }

        return $result;
    }

    /**
     * List the portal operations on a site that the emergency stop interrupted.
     *
     * @param  string  $siteId  Site identifier.
     * @return array<int, array{0: string, 1: string}> Operation type and identifier pairs.
     */
    public function interruptedOperations(string $siteId): array
    {
        $operations = [];
        foreach (SiteRecovery::where('site_id', $siteId)->whereIn('state', ['queued', 'running', 'unknown'])->pluck('id') as $id) {
            $operations[] = ['recovery', (string) $id];
        }
        foreach (SiteSyncRun::where('site_id', $siteId)->whereIn('state', ['queued', 'running', 'unknown'])->pluck('id') as $id) {
            $operations[] = ['sync', (string) $id];
        }
        foreach (SiteBackup::where('site_id', $siteId)->where(fn ($query) => $query->whereIn('state', ['queued', 'running', 'transferring', 'unknown'])
            ->orWhereNotNull('transfer_cancel_requested_at'))->pluck('id') as $id) {
            $operations[] = ['backup', (string) $id];
        }
        foreach (RuntimeUpgradeRun::where('site_id', $siteId)->whereIn('state', ['reserved', 'submitted', 'queued', 'running', 'unknown', 'settled'])->pluck('id') as $id) {
            $operations[] = ['runtime', (string) $id];
        }

        return $operations;
    }

    /**
     * Release only after worker inspection, proof that no portal process is still running an interrupted
     * operation, and durable cancellation of unaccepted runtime requests.
     *
     * @param  Site  $site  Operator-inspected site.
     * @param  bool  $attested  Whether the operator confirmed the queue workers were restarted when exit could not be proven.
     * @return array{released: bool, message: string, unproven: int} Release outcome and unproven attempt count.
     */
    public function release(Site $site, bool $attested = false): array
    {
        return DB::transaction(function () use ($site, $attested): array {
            $current = Site::lockForUpdate()->findOrFail($site->id);
            if ($current->emergency_stop_requested_at === null) {
                return ['released' => false, 'message' => Copy::text('pages.shared.issues.emergency.not-stopped'), 'unproven' => 0];
            }
            $results = $current->emergency_stop_results ?? [];
            $interrupted = $this->interruptedOperations($site->id);
            $unproven = app(OperationAttempts::class)->unproven($interrupted)->count();
            if ($unproven > 0 && ! $attested) {
                return ['released' => false, 'message' => Copy::text('pages.shared.issues.emergency.unproven', ['count' => $unproven]), 'unproven' => $unproven];
            }
            $runtimeRuns = RuntimeUpgradeRun::where('site_id', $site->id)
                ->whereIn('state', ['submitted', 'queued', 'running', 'unknown', 'cancelled'])
                ->whereIn('id', SiteEnvironment::where('site_id', $site->id)->where('worker_action_pending', 'like', 'runtime:%')
                    ->pluck('worker_action_pending')->map(fn ($action) => substr($action, 8)))->lockForUpdate()->get();
            foreach ($runtimeRuns as $run) {
                if ($run->recovery_id !== null || ! collect($results)->contains(fn ($target) => $target['worker_id'] === $run->worker_connection_id
                    && $target['slug'] === $run->worker_site_slug)) {
                    return ['released' => false, 'message' => Copy::text('pages.shared.issues.emergency.runtime-recovery'), 'unproven' => 0];
                }
            }
            $unacceptedRuntimeBackups = SiteBackup::whereIn('id', $runtimeRuns->modelKeys())->where('provenance', 'runtime')
                ->whereNull('size')->whereNull('sha256')->get()
                ->filter(fn ($backup) => $backup->reservation_action === 'runtime:'.$backup->id);
            $proofs = [];
            foreach ($results as $index => $target) {
                try {
                    $connection = WorkerConnection::findOrFail($target['worker_id']);
                    $proofs[$index] = AerisWorker::forConnection($connection)->inspectEmergency($target['slug']);
                    $results[$index]['observation'] = Copy::text('pages.shared.issues.emergency.inspected');
                } catch (Throwable $exception) {
                    report($exception);
                    $results[$index]['observation'] = $exception instanceof RuntimeException
                        ? $exception->getMessage() : Copy::text('pages.shared.issues.emergency.inspection-failed');
                    $current->forceFill(['emergency_stop_results' => $results])->saveOrFail();

                    return ['released' => false, 'message' => Copy::text('pages.shared.issues.emergency.inspection-failed'), 'unproven' => $unproven];
                }
            }
            foreach ($results as $index => $target) {
                try {
                    $connection = WorkerConnection::findOrFail($target['worker_id']);
                    $cancellations = $runtimeRuns->filter(fn ($run) => $run->worker_connection_id === $target['worker_id']
                        && $run->worker_site_slug === $target['slug']);
                    AerisWorker::forConnection($connection)->releaseEmergency($target['slug'], $proofs[$index], $cancellations->modelKeys());
                    $results[$index]['observation'] = Copy::text('pages.shared.issues.emergency.worker-released');
                } catch (Throwable $exception) {
                    report($exception);
                    $results[$index]['observation'] = $exception instanceof RuntimeException
                        ? $exception->getMessage() : Copy::text('pages.shared.issues.emergency.release-failed');
                    $current->forceFill(['emergency_stop_results' => $results])->saveOrFail();

                    return ['released' => false, 'message' => Copy::text('pages.shared.issues.emergency.release-failed'), 'unproven' => $unproven];
                }
            }
            foreach ($runtimeRuns as $run) {
                $run->update(['state' => 'cancelled', 'phase' => 'cancelled before acceptance', 'error' => null]);
                SiteEnvironment::where('site_id', $site->id)->where('worker_action_pending', 'runtime:'.$run->id)
                    ->update(['worker_action_pending' => null, 'status' => 'stopped', 'status_revision' => DB::raw('status_revision + 1')]);
            }
            foreach ($unacceptedRuntimeBackups as $backup) {
                $backup->update(['state' => 'failed', 'phase' => 'not_started', 'transfer_cancel_requested_at' => null,
                    'finished_at' => now(), 'error' => Copy::text('messages.sites.backups.service.runtime-not-started')]);
            }
            SiteEnvironment::where('site_id', $site->id)->where('worker_action_pending', 'emergency-stop')
                ->update(['worker_action_pending' => null]);
            app(OperationAttempts::class)->abandon($interrupted);
            $this->pauseInterrupted($site->id, $unacceptedRuntimeBackups->modelKeys());
            $current->forceFill(['emergency_stop_requested_at' => null, 'emergency_stop_results' => null])->saveOrFail();

            return ['released' => true, 'message' => Copy::text('pages.shared.issues.emergency.released'), 'unproven' => 0];
        }, attempts: 3);
    }

    /**
     * Leave each interrupted operation in a state its own controls can continue from.
     *
     * Moves, restores and syncs wait for an operator to resume them; their safety backups return to the
     * operation that owns them. Standalone backups are failed so a fresh backup can be taken.
     *
     * @param  string  $siteId  Released site.
     * @param  array<int, string>  $settledBackups  Backups already settled by runtime cancellation.
     * @return void
     */
    private function pauseInterrupted(string $siteId, array $settledBackups): void
    {
        $paused = Copy::text('pages.shared.issues.emergency.paused');
        SiteRecovery::where('site_id', $siteId)->whereIn('state', ['queued', 'running', 'unknown'])
            ->update(['state' => 'unknown', 'error' => $paused, 'error_code' => Problem::Interrupted->value]);
        SiteSyncRun::where('site_id', $siteId)->whereIn('state', ['queued', 'running', 'unknown'])
            ->update(['state' => 'unknown', 'error' => $paused, 'error_code' => Problem::Interrupted->value]);
        $backups = SiteBackup::where('site_id', $siteId)->whereNotIn('id', $settledBackups)
            ->where(fn ($query) => $query->whereIn('state', ['queued', 'running', 'transferring', 'unknown'])
                ->orWhereNotNull('transfer_cancel_requested_at'))->get();
        foreach ($backups as $backup) {
            if ($backup->site_recovery_id !== null || $backup->reservation_action !== 'backup') {
                $backup->update(['state' => 'running', 'phase' => 'paused', 'transfer_cancel_requested_at' => null, ...OperationProblems::CLEARED]);
            } else {
                $backup->update(['state' => 'failed', 'phase' => 'stopped', 'transfer_cancel_requested_at' => null,
                    'finished_at' => now(), 'error' => Copy::text('pages.shared.issues.emergency.backup-stopped')]);
            }
        }
    }

    /**
     * Clear lifecycle blocks the emergency stop superseded, using each released worker's current state.
     *
     * @param  Site  $site  Released site.
     * @param  array<int, array<string, mixed>>  $placements  Placements the worker inspected and released.
     * @return int Environments that still have an unresolved block.
     */
    private function settleEnvironments(Site $site, array $placements): int
    {
        $released = collect($placements)->map(fn ($target) => $target['worker_id'].':'.$target['slug']);
        $unsettled = 0;
        $environments = SiteEnvironment::where('site_id', $site->id)
            ->whereIn('worker_action_pending', [...EnvironmentIssues::PLAIN_ACTIONS, 'backup'])->get();
        foreach ($environments as $environment) {
            if (! $environment->worker_claim_confirmed || $environment->worker_deletion_pending
                || ! $released->contains($environment->worker_connection_id.':'.$environment->worker_site_slug)) {
                $unsettled++;

                continue;
            }
            try {
                $state = AerisWorker::forConnection(WorkerConnection::findOrFail($environment->worker_connection_id))
                    ->getSite($environment->worker_site_slug);
                if (! EnvironmentIssues::provesIdle($environment, $state)) {
                    $unsettled++;

                    continue;
                }
                DB::transaction(function () use ($environment, $state): void {
                    $site = Site::lockForUpdate()->findOrFail($environment->site_id);
                    $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
                    if ($site->emergency_stop_requested_at !== null || $current->status_revision !== $environment->status_revision
                        || $current->worker_action_pending !== $environment->worker_action_pending) {
                        return;
                    }
                    if ($current->worker_action_pending === 'resources') {
                        $current->resource_allocation = $state['resources'];
                        $current->size_snapshot = EnvironmentSizes::snapshotFromWorker($current->name, $state);
                        $plan = $site->resource_plan;
                        if ($plan !== null) {
                            $plan[$current->name] = $state['resources'];
                            $site->update(['resource_plan' => $plan]);
                        }
                    }
                    $current->update(['worker_action_pending' => null, 'status' => $state['status'], 'error' => $state['error'],
                        'status_revision' => $current->status_revision + 1, ...EnvironmentIssues::CLEARED]);
                });
            } catch (Throwable $exception) {
                report($exception);
                $unsettled++;
            }
        }

        return $unsettled;
    }

    /**
     * Recheck cached confirmations before retrying stops against recorded worker placements.
     *
     * @param  Site  $site  Fenced site.
     * @param  array<int, array<string, mixed>>  $targets  Recorded placements.
     * @return array<int, array<string, mixed>> Current stop results.
     */
    private function requestStops(Site $site, array $targets): array
    {
        foreach ($targets as $index => $target) {
            DB::transaction(function () use ($site, $index, $target): void {
                $current = Site::lockForUpdate()->findOrFail($site->id);
                $results = $current->emergency_stop_results ?? [];
                if ($current->emergency_stop_requested_at === null || ! isset($results[$index])
                    || $results[$index]['worker_id'] !== $target['worker_id'] || $results[$index]['slug'] !== $target['slug']) {
                    return;
                }
                try {
                    $connection = WorkerConnection::find($target['worker_id']);
                    if (! $connection) {
                        throw new RuntimeException(Copy::text('pages.shared.issues.emergency.worker-missing'));
                    }
                    $worker = AerisWorker::forConnection($connection);
                    if ($results[$index]['state'] === 'confirmed') {
                        try {
                            $worker->inspectEmergency($target['slug']);

                            return;
                        } catch (RuntimeException $exception) {
                            report($exception);
                        }
                    }
                    $worker->emergencyStop($target['slug']);
                    $results[$index]['state'] = 'confirmed';
                    $results[$index]['message'] = Copy::text('pages.shared.issues.emergency.stopped');
                } catch (Throwable $exception) {
                    report($exception);
                    $results[$index]['state'] = 'unconfirmed';
                    $results[$index]['message'] = $exception instanceof RuntimeException
                        ? $exception->getMessage() : Copy::text('pages.shared.issues.emergency.stop-unconfirmed');
                }
                $current->forceFill(['emergency_stop_results' => $results])->saveOrFail();
            }, attempts: 3);
        }

        return $site->fresh()->emergency_stop_results ?? [];
    }

    /**
     * Persist checked observations without changing the site's emergency fence.
     *
     * @param  Site  $site  Fenced site.
     * @param  int  $index  Recorded placement index.
     * @param  array<string, mixed>  $target  Checked placement and observation.
     * @param  bool  $observationOnly  Restrict writes to observations and checked confirmation fields.
     * @return void
     */
    private function saveTarget(Site $site, int $index, array $target, bool $observationOnly = false): void
    {
        DB::transaction(function () use ($site, $index, $target, $observationOnly): void {
            $current = Site::lockForUpdate()->findOrFail($site->id);
            abort_if($current->emergency_stop_requested_at === null, 409);
            $results = $current->emergency_stop_results ?? [];
            if (! isset($results[$index]) || $results[$index]['worker_id'] !== $target['worker_id']
                || $results[$index]['slug'] !== $target['slug']) {
                return;
            }
            if ($observationOnly) {
                $results[$index]['observation'] = $target['observation'];
                $results[$index]['checked_at'] = $target['checked_at'];
                $results[$index]['state'] = $target['state'];
                $results[$index]['message'] = $target['message'];
            } elseif ($results[$index]['state'] !== 'confirmed') {
                $results[$index] = $target;
            }
            $current->forceFill(['emergency_stop_results' => $results])->saveOrFail();
        });
    }
}
