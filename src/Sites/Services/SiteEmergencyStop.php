<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Support\Copy;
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
                throw ValidationException::withMessages(['emergency_stop' => 'An emergency stop is already recorded; inspection is required.'])->status(409);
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
                    'state' => 'pending', 'message' => 'Stop has not yet been confirmed.'];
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
                        'error' => 'Emergency stop requested. Work and data require inspection.']);
                } else {
                    $recovery->update(['operation_generation' => $recovery->operation_generation + 1]);
                }
            }
            foreach ($syncs as $run) {
                $run->update(['state' => 'unknown', 'cancel_requested' => true,
                    'operation_generation' => $run->operation_generation + 1,
                    'error' => 'Emergency stop requested. Work and data require inspection.']);
            }
            // Re-read after locking environments to include backups reserved concurrently.
            $backups = SiteBackup::where('site_id', $site->id)->whereIn('state', $activeBackupStates)
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($backups as $backup) {
                $add($backup->worker_connection_id, $backup->worker_site_slug);
                $backup->update(['state' => 'unknown', 'phase' => 'cancellation_requested',
                    'transfer_cancel_requested_at' => now(), 'error' => 'Emergency stop requested. Transfer and worker status are unconfirmed.']);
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
            $targets[$index]['message'] = 'Worker stopping has not been freshly confirmed; inspect this placement or retry stop.';
            try {
                $connection = WorkerConnection::findOrFail($target['worker_id']);
                $worker = AerisWorker::forConnection($connection);
                $identity = $worker->identity();
                if (! $identity['emergency_stop_supported']) {
                    $observation = 'This worker does not support emergency stop. Update and restart it, then retry the stop.';
                    try {
                        $state = $worker->getSite($target['slug']);
                        $observation .= ' The worker reports environment status: '.$state['status'].'. This does not confirm that interrupted work has finished.';
                    } catch (Throwable) {
                        $observation .= ' The environment status could not be checked.';
                    }
                } elseif ($identity['emergency_release_supported']) {
                    $worker->inspectEmergency($target['slug']);
                    $targets[$index]['state'] = 'confirmed';
                    $targets[$index]['message'] = 'Worker inspection confirmed no active operation or running owned containers. Data inspection is still required.';
                    $observation = 'Worker termination was confirmed by inspection. This does not release the site or confirm portal transfers have finished.';
                } else {
                    $state = $worker->getSite($target['slug']);
                    $observation = 'Worker reports environment status: '.$state['status'].'. This does not confirm that interrupted work or portal transfers have finished.';
                }
            } catch (Throwable $exception) {
                report($exception);
                $observation = 'Status could not be checked. Inspect this worker and its connection; stopping remains unconfirmed.';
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
    public function checkAndRelease(Site $site): array
    {
        $site = $site->fresh();
        if ($site->emergency_stop_requested_at === null) {
            return ['released' => false, 'message' => 'No emergency stop is recorded.'];
        }
        $results = $site->emergency_stop_results ?? [];
        if (collect($results)->contains(fn ($target) => ($target['state'] ?? null) !== 'confirmed')) {
            $this->requestStops($site, $results);
        }
        $result = $this->release($site);
        if ($result['released']) {
            $unsettled = $this->settleEnvironments($site, $results);
            $result['message'] = $unsettled === 0
                ? 'The site is released. Environments can be started again.'
                : 'The site is released, but '.$unsettled.' environment '.($unsettled === 1 ? 'operation still needs' : 'operations still need').' checking.';
        }

        return $result;
    }

    /**
     * Release only after worker inspection and durable cancellation of unaccepted runtime requests.
     *
     * @param  Site  $site  Operator-inspected site.
     * @return array{released: bool, message: string} Confirmed release or explicit retained block.
     */
    public function release(Site $site): array
    {
        return DB::transaction(function () use ($site): array {
            $current = Site::lockForUpdate()->findOrFail($site->id);
            if ($current->emergency_stop_requested_at === null) {
                return ['released' => false, 'message' => 'No emergency stop is recorded.'];
            }
            $results = $current->emergency_stop_results ?? [];
            if ($results === []) {
                return ['released' => false, 'message' => 'No placements were recorded. Inspect the site manually; the block remains.'];
            }
            if (collect($results)->contains(fn ($target) => $target['legacy_unconfirmed'] ?? false)) {
                return ['released' => false, 'message' => 'An older worker could not confirm termination of its original operations. Updating it does not prove those processes exited; the block remains.'];
            }
            $runtimeRuns = RuntimeUpgradeRun::where('site_id', $site->id)
                ->whereIn('state', ['submitted', 'queued', 'running', 'unknown', 'cancelled'])
                ->whereIn('id', SiteEnvironment::where('site_id', $site->id)->where('worker_action_pending', 'like', 'runtime:%')
                    ->pluck('worker_action_pending')->map(fn ($action) => substr($action, 8)))->lockForUpdate()->get();
            foreach ($runtimeRuns as $run) {
                if ($run->recovery_id !== null || ! collect($results)->contains(fn ($target) => $target['worker_id'] === $run->worker_connection_id
                    && $target['slug'] === $run->worker_site_slug)) {
                    return ['released' => false, 'message' => 'A runtime recovery or placement still requires inspection; the block remains.'];
                }
            }
            $unacceptedRuntimeBackups = SiteBackup::whereIn('id', $runtimeRuns->modelKeys())->where('provenance', 'runtime')
                ->whereNull('size')->whereNull('sha256')->get()
                ->filter(fn ($backup) => $backup->reservation_action === 'runtime:'.$backup->id);
            // A lease expiring is not evidence that an older PHP process exited.
            if (SiteBackup::where('site_id', $site->id)
                ->whereNotIn('id', $unacceptedRuntimeBackups->modelKeys())
                ->where(fn ($query) => $query->whereIn('state', ['queued', 'running', 'transferring', 'unknown'])
                    ->orWhereNotNull('transfer_cancel_requested_at'))->exists()) {
                return ['released' => false, 'message' => 'A portal backup or transfer remains unconfirmed. This version cannot prove that the original queue process exited, so release is unavailable; the block remains. Inspect the process and data manually.'];
            }
            if (SiteRecovery::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown'])->exists()
                || SiteSyncRun::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown'])->exists()) {
                return ['released' => false, 'message' => 'A portal move, restore, or sync remains unconfirmed. This version cannot prove that the original queue process exited, so release is unavailable; the block remains. Inspect the process and data manually.'];
            }
            $proofs = [];
            foreach ($results as $index => $target) {
                try {
                    $connection = WorkerConnection::findOrFail($target['worker_id']);
                    $proofs[$index] = AerisWorker::forConnection($connection)->inspectEmergency($target['slug']);
                    $results[$index]['observation'] = 'Worker inspection confirmed no active operation or running owned containers.';
                } catch (Throwable $exception) {
                    report($exception);
                    $results[$index]['observation'] = $exception instanceof RuntimeException
                        ? $exception->getMessage() : 'Worker inspection was not confirmed.';
                    $current->forceFill(['emergency_stop_results' => $results])->saveOrFail();

                    return ['released' => false, 'message' => 'Worker inspection was not confirmed. Review the placement details; the block remains.'];
                }
            }
            foreach ($results as $index => $target) {
                try {
                    $connection = WorkerConnection::findOrFail($target['worker_id']);
                    $cancellations = $runtimeRuns->filter(fn ($run) => $run->worker_connection_id === $target['worker_id']
                        && $run->worker_site_slug === $target['slug']);
                    AerisWorker::forConnection($connection)->releaseEmergency($target['slug'], $proofs[$index], $cancellations->modelKeys());
                    $results[$index]['observation'] = 'Worker inspection fence released; data cleanup remains your responsibility.';
                } catch (Throwable $exception) {
                    report($exception);
                    $results[$index]['observation'] = $exception instanceof RuntimeException
                        ? $exception->getMessage() : 'Worker release was not confirmed.';
                    $current->forceFill(['emergency_stop_results' => $results])->saveOrFail();

                    return ['released' => false, 'message' => 'Worker release was incomplete. Some worker fences may already be released; the portal block remains. Review the placement details and retry.'];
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
            $current->forceFill(['emergency_stop_requested_at' => null, 'emergency_stop_results' => null])->saveOrFail();

            return ['released' => true, 'message' => 'The emergency stop block was released. Other operation review blocks remain in place.'];
        }, attempts: 3);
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
            ->whereIn('worker_action_pending', EnvironmentIssues::PLAIN_ACTIONS)->get();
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
                        throw new RuntimeException('Worker connection not found; inspect this placement.');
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
                    $results[$index]['message'] = 'Worker confirmed its owned containers stopped. Data inspection is still required.';
                } catch (Throwable $exception) {
                    report($exception);
                    $results[$index]['state'] = 'unconfirmed';
                    $results[$index]['message'] = $exception instanceof RuntimeException
                        ? $exception->getMessage() : 'Stop was not confirmed; inspect this placement.';
                    if (str_contains($results[$index]['message'], 'does not support emergency stop')) {
                        $results[$index]['legacy_unconfirmed'] = true;
                    }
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
