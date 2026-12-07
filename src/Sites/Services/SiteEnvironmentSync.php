<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Throwable;

class SiteEnvironmentSync
{
    /**
     * Fence queued retries before revoking SSH and interrupting native synchronization.
     *
     * @param  SiteEnvironment  $environment  The environment whose access is revoked.
     * @return void
     */
    public function disableSsh(SiteEnvironment $environment): void
    {
        $selectiveId = $this->requestSelectiveCancellation($environment);
        try {
            $runs = Cache::lock('site-sync:'.$environment->site_id, 1100)->block(5, function () use ($environment, $selectiveId) {
                $operations = app(SiteEnvironmentOperations::class);
                if ($selectiveId !== null) {
                    $run = SiteSyncRun::findOrFail($selectiveId);
                    $members = SiteEnvironment::where('site_id', $run->site_id)->orderBy('id')->get();
                    $source = $members->firstWhere('name', $run->source);
                    $destination = $members->firstWhere('name', $run->destination);
                    abort_unless($source && $destination && $run->cancel_requested, 409);
                    if ($source->worker_connection_id === $destination->worker_connection_id) {
                        $this->assertSyncGeneration($run, $run->operation_generation);
                        $root = $this->localGroupRoot($members, $source, $destination);
                        abort_unless($root
                            && $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $run->placement
                            && $members->every(fn ($member) => $member->worker_claim_confirmed && ! $member->worker_deletion_pending
                                && $member->worker_action_pending === 'sync:'.$run->id), 409);
                        if ($members->contains(fn ($member) => $member->worker_connection_id !== $members->first()->worker_connection_id)) {
                            $this->assertLocalSyncPlacement($run);
                        }
                        $operations->workerForIndividual($root)->cancelEnvironmentSync($root->worker_site_slug, $run->id, $run->source, $run->destination, retainFence: true);
                        throw new RuntimeException(Copy::text('messages.sites.synchronization.service.ssh-revocation-waits-for-sync-cancellation'));
                    }
                    if (in_array($run->state, ['queued', 'running', 'unknown'], true)) {
                        $run = $this->reconcileDistributed($run, $members, $source, $destination, true);
                    }
                    if ($run->state !== 'cancelled') {
                        throw new RuntimeException(Copy::text('messages.sites.synchronization.service.ssh-revocation-waits-for-sync-cancellation'));
                    }
                    Cache::lock('site-automation:'.$environment->site_id, 240)->block(5, function () use ($operations, $environment): void {
                        $current = $environment->fresh();
                        $operations->assertIdle($current);
                        abort_unless($current->worker_connection_id === $environment->worker_connection_id
                            && $current->worker_site_slug === $environment->worker_site_slug, 409);
                        $operations->workerForIndividual($current)->disableSsh($current->worker_site_slug);
                    });

                    return collect();
                }
                $operations->assertIdle($environment->fresh());
                $runs = SiteSyncRun::where('site_id', $environment->site_id)
                    ->whereIn('state', ['queued', 'running', 'unknown'])
                    ->where(fn ($query) => $query->where('source', $environment->name)->orWhere('destination', $environment->name))->get();
                foreach ($runs as $run) {
                    $run->update(['cancel_requested' => true]);
                }
                try {
                    $root = $environment->site->rootEnvironment;
                    abort_unless($root !== null, 409, Copy::text('messages.shared.guards.the-development-environment-is-missing'));
                    $worker = $operations->workerFor($root);
                    foreach ($runs as $run) {
                        $worker->cancelEnvironmentSync($root->worker_site_slug, $run->id, $run->source, $run->destination);
                    }
                } finally {
                    Cache::lock('site-automation:'.$environment->site_id, 240)->block(5,
                        fn () => $operations->workerForIndividual($environment)->disableSsh($environment->worker_site_slug));
                }

                return $runs;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.synchronization.service.another-site-automation-operation-is-running-please'), previous: $exception);
        }
        foreach ($runs as $run) {
            $this->reconcile($run, inspectOnly: true);
        }
    }

    /**
     * Record cancellation before waiting for a selective sync's long-running lock.
     *
     * @param  SiteEnvironment  $environment  Authorized SSH environment snapshot.
     * @return string|null The selective run to settle, or null for the existing idle path.
     */
    private function requestSelectiveCancellation(SiteEnvironment $environment): ?string
    {
        if (! str_starts_with($environment->worker_action_pending ?? '', 'sync:')) {
            return null;
        }

        return DB::transaction(function () use ($environment): ?string {
            $site = Site::lockForUpdate()->findOrFail($environment->site_id);
            abort_if($site->emergency_stop_requested_at !== null, 409);
            $run = SiteSyncRun::lockForUpdate()->findOrFail(substr($environment->worker_action_pending, 5));
            $members = $site->environments()->orderBy('id')->lockForUpdate()->get();
            $current = $members->firstWhere('id', $environment->id);
            abort_unless($run->site_id === $site->id && $current
                && $current->worker_action_pending === 'sync:'.$run->id
                && $current->worker_connection_id === $environment->worker_connection_id
                && $current->worker_site_slug === $environment->worker_site_slug
                && in_array($current->name, [$run->source, $run->destination], true)
                && $run->selection !== null && in_array($run->state, ['queued', 'running', 'unknown'], true), 409);
            $source = $members->firstWhere('name', $run->source);
            $destination = $members->firstWhere('name', $run->destination);
            abort_unless($source && $destination, 409);
            if ($source->worker_connection_id !== $destination->worker_connection_id) {
                $this->assertDistributedSyncPlacement($run);
            } else {
                $root = $this->localGroupRoot($members, $source, $destination);
                abort_unless($root
                    && $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $run->placement
                    && $members->every(fn ($member) => $member->worker_claim_confirmed && ! $member->worker_deletion_pending
                        && $member->worker_action_pending === 'sync:'.$run->id), 409);
                if ($members->contains(fn ($member) => $member->worker_connection_id !== $members->first()->worker_connection_id)) {
                    $this->assertLocalSyncPlacement($run);
                }
            }
            $run->update(['cancel_requested' => true]);

            return $run->id;
        });
    }

    /**
     * Start or inspect the same worker operation without repeating a data mutation.
     *
     * @param  SiteSyncRun  $run  The durable approved operation.
     * @param  bool  $restore  Explicit permission to retry only SSH restoration.
     * @param  bool  $inspectOnly  Whether a user is reconciling an uncertain result.
     * @return SiteSyncRun The confirmed public operation state.
     */
    public function reconcile(SiteSyncRun $run, bool $restore = false, bool $inspectOnly = false): SiteSyncRun
    {
        if ($run->selection !== null) {
            return $this->reconcileSelective($run, $inspectOnly);
        }

        return $this->reconcileLegacy($run, $restore, $inspectOnly);
    }

    /**
     * Resume monitoring the same approved operation without a new worker UUID.
     *
     * @param  SiteSyncRun  $run  Native operation with an unconfirmed outcome.
     * @return void
     */
    public function resume(SiteSyncRun $run): void
    {
        try {
            Cache::lock('site-sync:'.$run->site_id, 1100)->block(5, function () use ($run): void {
                $current = DB::transaction(function () use ($run): SiteSyncRun {
                    $site = Site::lockForUpdate()->findOrFail($run->site_id);
                    $current = SiteSyncRun::lockForUpdate()->findOrFail($run->id);
                    abort_if($site->emergency_stop_requested_at !== null, 409);
                    abort_unless($current->selection !== null && $current->state === 'unknown', 409);
                    $current->update(['state' => 'queued', 'error' => null, 'finished_at' => null]);

                    return $current;
                });
                try {
                    RunSiteEnvironmentSync::dispatch($current->id, $current->operation_generation)->afterCommit();
                    OperationTelemetry::model($current, 'queued');
                } catch (Throwable $exception) {
                    report($exception);
                    DB::transaction(function () use ($current): void {
                        $changed = SiteSyncRun::whereKey($current->id)->where('operation_generation', $current->operation_generation)
                            ->where('state', 'queued')->update(['state' => 'unknown', 'error' => Copy::text('messages.sites.synchronization.service.monitoring-could-not-be-queued-the-original')]);
                        if ($changed && ($failed = SiteSyncRun::find($current->id))) {
                            OperationTelemetry::model($failed, 'monitoring_failed');
                            app(AlertEvents::class)->operation($failed);
                        }
                    });
                    throw new RuntimeException(Copy::text('messages.sites.synchronization.service.monitoring-could-not-be-resumed'), previous: $exception);
                }
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.synchronization.service.this-synchronization-is-still-being-processed'), previous: $exception);
        }
    }

    /**
     * Release an inspected native failure without ever repeating a data copy.
     *
     * @param  SiteSyncRun  $run  Authorized operation awaiting operator inspection.
     * @return void
     */
    public function release(SiteSyncRun $run): void
    {
        try {
            Cache::lock('site-sync:'.$run->site_id, 1100)->block(5, function () use ($run): void {
                $run = $run->fresh();
                abort_if(Site::whereKey($run->site_id)->whereNotNull('emergency_stop_requested_at')->exists(), 409);
                abort_unless($run->selection !== null && in_array($run->state, ['failed', 'unknown'], true), 409);
                $backup = SiteBackup::findOrFail($run->safety_backup_id);
                $members = SiteEnvironment::where('site_id', $run->site_id)->orderBy('id')->get();
                abort_unless($members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $run->placement
                    && $members->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id), 409);
                $source = $members->firstWhere('name', $run->source);
                $destination = $members->firstWhere('name', $run->destination);
                abort_unless($source && $destination, 409);
                if ($source->worker_connection_id !== $destination->worker_connection_id) {
                    $this->releaseDistributed($run, $members, $source, $destination);

                    return;
                }
                abort_unless(in_array($backup->state, ['ready', 'failed'], true), 409, Copy::text('messages.shared.guards.settle-the-destination-safety-backup-before-releasing'));
                if ($members->contains(fn ($member) => $member->worker_connection_id !== $members->first()->worker_connection_id)) {
                    $this->assertLocalSyncPlacement($run);
                }
                $root = $this->localGroupRoot($members, $source, $destination);
                $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($root);
                $status = $worker->cancelEnvironmentSync($root->worker_site_slug, $run->id, $run->source, $run->destination);
                abort_unless(in_array($status['state'], ['failed', 'succeeded'], true) && $status['ssh_restored'], 409, Copy::text('messages.shared.guards.the-worker-has-not-confirmed-this-operation'));
                $observations = [];
                foreach ($members as $member) {
                    $observed = app(SiteEnvironmentOperations::class)->workerForIndividual($member)->getSite($member->worker_site_slug);
                    abort_unless(in_array($observed['status'], ['ready', 'stopped', 'failed'], true)
                        && $observed['url'] === $member->url && $observed['port'] === $member->port, 409);
                    $observations[$member->id] = $observed;
                }
                DB::transaction(function () use ($run, $members, $observations, $status): void {
                    $site = Site::lockForUpdate()->findOrFail($run->site_id);
                    $currentRun = SiteSyncRun::lockForUpdate()->findOrFail($run->id);
                    abort_if($site->emergency_stop_requested_at !== null
                        || $currentRun->operation_generation !== $run->operation_generation, 409);
                    foreach ($members as $member) {
                        $current = SiteEnvironment::lockForUpdate()->findOrFail($member->id);
                        abort_unless($current->worker_action_pending === 'sync:'.$run->id, 409);
                        $current->update(['worker_action_pending' => null, 'status' => $observations[$member->id]['status'],
                            'error' => $observations[$member->id]['error'], 'status_checked_at' => now(), 'status_check_error' => null,
                            'status_revision' => $current->status_revision + 1]);
                    }
                    $currentRun->update(['state' => $status['state'] === 'succeeded' ? 'succeeded' : 'cancelled',
                        'phase' => 'released', 'finished_at' => now(),
                        'error' => $status['state'] === 'succeeded' ? null : Copy::text('messages.sites.synchronization.service.released-after-operator-inspection-synchronization-was-not')]);
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.synchronization.service.this-synchronization-is-still-being-processed'), previous: $exception);
        }
    }

    /**
     * Finish an operation approved before native selective synchronization existed.
     *
     * @param  SiteSyncRun  $run  Persisted legacy journal.
     * @param  bool  $restore  Restore only temporary SSH.
     * @param  bool  $inspectOnly  Inspect rather than start.
     * @return SiteSyncRun Confirmed legacy state.
     */
    private function reconcileLegacy(SiteSyncRun $run, bool $restore, bool $inspectOnly): SiteSyncRun
    {
        try {
            return Cache::lock('site-sync:'.$run->site_id, 180)->block(5, function () use ($run, $restore, $inspectOnly): SiteSyncRun {
                $generation = $run->operation_generation ?? 0;
                $run = $run->fresh();
                $this->assertSyncGeneration($run, $generation);
                $site = Site::findOrFail($run->site_id);
                $operations = app(SiteEnvironmentOperations::class);
                $root = $site->rootEnvironment;
                abort_unless($root !== null, 409, Copy::text('messages.shared.guards.the-development-environment-is-missing'));
                $worker = $operations->workerFor($root);
                if ($run->state === 'queued' && ! $inspectOnly && ! $restore && ! $run->cancel_requested) {
                    $source = $site->environments()->where('name', $run->source)->firstOrFail();
                    $credential = app(SiteSshKeys::class)->ensure($source, runId: $run->id);
                    $result = $worker->startEnvironmentSync($root->worker_site_slug, $run->id, $run->source, $run->destination, $credential->private_key, $run->temporary_ssh);
                } else {
                    $result = $worker->environmentSyncStatus($root->worker_site_slug, $run->id, $restore);
                }
                $terminal = in_array($result['state'], ['succeeded', 'failed'], true);
                $uncertain = $terminal && ! $result['ssh_restored'];
                $this->advanceSync($run, [
                    'state' => $uncertain ? 'unknown' : $result['state'],
                    'ssh_restored' => $result['ssh_restored'],
                    'error' => $uncertain ? Copy::text('messages.sites.synchronization.service.the-worker-has-not-confirmed-restoration-of') : $result['error'],
                    'finished_at' => $terminal && ! $uncertain ? now() : null,
                ]);

                return $run;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.synchronization.service.another-site-synchronization-operation-is-running-please'), previous: $exception);
        }
    }

    /**
     * Reserve both endpoints and a safety snapshot before dispatching native sync.
     *
     * @param  Site  $site  Authorized logical collection.
     * @param  string  $source  Selected source name.
     * @param  string  $destination  Selected destination name.
     * @param  array<string, mixed>  $selection  Validated content choices.
     * @return SiteSyncRun Durable operation with immutable endpoint placements.
     */
    public function queue(Site $site, string $source, string $destination, array $selection): SiteSyncRun
    {
        $selection = validator($selection, [
            'theme' => ['required', 'boolean'], 'plugins' => ['required', 'boolean'],
            'uploads' => ['required', 'boolean'], 'database' => ['required', 'boolean'],
            'tables' => ['present', 'array', 'max:500'],
            'tables.*' => ['required', 'string', 'distinct', 'max:64', 'regex:/\A[A-Za-z0-9_]+\z/'],
        ])->validate();
        foreach (['theme', 'plugins', 'uploads', 'database'] as $key) {
            $selection[$key] = (bool) $selection[$key];
        }
        sort($selection['tables'], SORT_STRING);
        if ($source === $destination || (! $selection['theme'] && ! $selection['plugins'] && ! $selection['uploads'] && ! $selection['database'] && $selection['tables'] === [])
            || ($selection['database'] && $selection['tables'] !== [])) {
            throw ValidationException::withMessages(['sync' => Copy::text('messages.sites.synchronization.service.choose-different-environments-and-at-least-one')]);
        }
        $queue = config('queue.default');
        if (! in_array(config('queue.connections.'.$queue.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$queue.'.retry_after') <= 1050) {
            throw new RuntimeException(Copy::text('messages.sites.synchronization.service.configure-a-database-or-redis-queue-with'));
        }
        try {
            return Cache::lock('site-automation:'.$site->id, 240)->block(5, function () use ($site, $source, $destination, $selection): SiteSyncRun {
                return DB::transaction(function () use ($site, $source, $destination, $selection): SiteSyncRun {
                    $current = Site::lockForUpdate()->findOrFail($site->id);
                    abort_unless($current->organization_id === $site->organization_id, 409);
                    $operations = app(SiteEnvironmentOperations::class);
                    $operations->assertSyncIdle($current);
                    $members = $current->environments()->orderBy('id')->lockForUpdate()->get();
                    foreach ($members as $member) {
                        $operations->assertIdle($member);
                    }
                    $root = $members->first();
                    $from = $members->firstWhere('name', $source);
                    $to = $members->firstWhere('name', $destination);
                    abort_unless($root && $from && $to, 422, Copy::text('messages.shared.guards.choose-two-existing-environments'));
                    abort_unless($from->status === 'ready' && $to->status === 'ready', 409, Copy::text('messages.shared.guards.start-both-environments-before-synchronizing'));
                    $distributed = $from->worker_connection_id !== $to->worker_connection_id;
                    if ($members->contains(fn ($member) => $member->worker_connection_id !== $root->worker_connection_id)) {
                        abort_unless(! $current->reserve_all_environments && $current->organization_id !== null, 409);
                        $workerIds = $members->pluck('worker_connection_id')->unique()->all();
                        abort_unless($current->organization->workerAssignments()->whereIn('worker_connection_id', $workerIds)
                            ->distinct()->count('worker_connection_id') === count($workerIds), 409);
                        foreach ($members as $member) {
                            $operations->workerForIndividual($member);
                        }
                    }
                    $operations->assertThemeEditingClosed($current);
                    if ($distributed) {
                        $worker = $operations->workerForIndividual($from);
                        $destinationWorker = $operations->workerForIndividual($to);
                        $worker->checkDistributedSyncSupport();
                        $destinationWorker->checkDistributedSyncSupport();
                        $destinationWorker->checkRecoverySupport();
                    } else {
                        $root = $this->localGroupRoot($members, $from, $to);
                        $worker = $operations->workerForIndividual($root);
                        $worker->checkSelectiveSyncSupport();
                        $worker->checkRecoverySupport();
                    }
                    if ($selection['tables'] !== []) {
                        $available = $worker->databaseTables($from->worker_site_slug);
                        if (array_diff($selection['tables'], $available) !== []) {
                            throw ValidationException::withMessages(['tables' => Copy::text('messages.sites.synchronization.service.the-source-tables-changed-reload-the-table')]);
                        }
                    }
                    $run = SiteSyncRun::create([
                        'site_id' => $current->id, 'source' => $source, 'destination' => $destination,
                        'selection' => $selection, 'phase' => 'safety_backup', 'temporary_ssh' => false, 'operation_generation' => 0,
                        'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all(),
                    ]);
                    $current->environments()->update(['worker_action_pending' => 'sync:'.$run->id, 'status_revision' => DB::raw('status_revision + 1')]);
                    $backup = app(SiteBackups::class)->reserveForSync($to->fresh(), $run);
                    $run->update(['safety_backup_id' => $backup->id]);
                    DB::afterCommit(function () use ($run): void {
                        try {
                            RunSiteEnvironmentSync::dispatch($run->id, $run->operation_generation);
                            OperationTelemetry::model($run, 'queued');
                        } catch (Throwable $exception) {
                            report($exception);
                            $run->update(['state' => 'unknown', 'error' => Copy::text('messages.sites.synchronization.service.synchronization-could-not-be-queued-contact-support')]);
                        }
                    });

                    return $run;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.synchronization.service.another-site-operation-is-running-please-retry'), previous: $exception);
        }
    }

    /**
     * Save the destination snapshot before starting or inspecting the same operation.
     *
     * @param  SiteSyncRun  $run  Approved selection and endpoint journal.
     * @param  bool  $inspectOnly  Do not dispatch a new worker operation.
     * @return SiteSyncRun Current state with fences retained for failures.
     */
    private function reconcileSelective(SiteSyncRun $run, bool $inspectOnly): SiteSyncRun
    {
        try {
            return Cache::lock('site-sync:'.$run->site_id, 1100)->block(5, function () use ($run, $inspectOnly): SiteSyncRun {
                $generation = $run->operation_generation ?? 0;
                $run = $run->fresh();
                $this->assertSyncGeneration($run, $generation);
                if (! in_array($run->state, ['queued', 'running', 'unknown'], true)) {
                    return $run;
                }
                if (! $inspectOnly && $run->state === 'unknown') {
                    $this->advanceSync($run, ['state' => 'queued', 'error' => null]);
                }
                $members = SiteEnvironment::where('site_id', $run->site_id)->orderBy('id')->get();
                abort_unless($members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $run->placement
                    && $members->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id), 409);
                $source = $members->firstWhere('name', $run->source);
                $destination = $members->firstWhere('name', $run->destination);
                abort_unless($source && $destination, 409);
                if ($source->worker_connection_id !== $destination->worker_connection_id) {
                    return $this->reconcileDistributed($run, $members, $source, $destination, $inspectOnly);
                }
                $partiallyDistributed = $members->contains(fn ($member) => $member->worker_connection_id !== $members->first()->worker_connection_id);
                if ($partiallyDistributed) {
                    $this->assertLocalSyncPlacement($run);
                }
                $root = $this->localGroupRoot($members, $source, $destination);
                $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($root);
                if ($run->phase === 'safety_backup') {
                    $backup = SiteBackup::findOrFail($run->safety_backup_id);
                    $backup = app(SiteBackups::class)->reconcile($backup);
                    if (in_array($backup->state, ['failed', 'unknown'], true)) {
                        $this->advanceSync($run, ['state' => 'failed', 'error' => Copy::text('messages.sites.synchronization.service.the-destination-safety-backup-did-not-complete'), 'finished_at' => now()]);

                        return $run;
                    }
                    if ($backup->state !== 'ready') {
                        return $run;
                    }
                    $stream = app(SiteBackups::class)->openVerified($backup);
                    fclose($stream);
                    if ($partiallyDistributed) {
                        $this->assertLocalSyncPlacement($run);
                    }
                    $this->advanceSync($run, ['phase' => 'synchronizing']);
                }
                $cancelRequested = SiteSyncRun::whereKey($run->id)->value('cancel_requested');
                $result = $cancelRequested
                    ? $worker->cancelEnvironmentSync($root->worker_site_slug, $run->id, $run->source, $run->destination, retainFence: true)
                    : ($inspectOnly
                        ? $worker->environmentSyncStatus($root->worker_site_slug, $run->id)
                        : $worker->startSelectiveEnvironmentSync($root->worker_site_slug, $run->id, $run->source, $run->destination, $run->selection));
                if ($partiallyDistributed) {
                    $this->assertLocalSyncPlacement($run);
                }
                $terminal = in_array($result['state'], ['succeeded', 'failed'], true);
                $settled = $result['ssh_restored'];
                $observations = [];
                if ($result['state'] === 'succeeded' && $settled) {
                    foreach ($members as $member) {
                        $observed = app(SiteEnvironmentOperations::class)->workerForIndividual($member)->getSite($member->worker_site_slug);
                        if ($partiallyDistributed) {
                            $this->assertLocalSyncPlacement($run);
                        }
                        if ($observed['url'] !== $member->url || $observed['port'] !== $member->port
                            || ! in_array($observed['status'], ['ready', 'stopped', 'removed', 'failed'], true)
                            || (in_array($member->name, [$run->source, $run->destination], true) && $observed['status'] !== 'ready')) {
                            throw new RuntimeException(Copy::text('messages.sites.synchronization.service.the-worker-has-not-confirmed-the-original'));
                        }
                        $observations[$member->id] = $observed;
                    }
                }
                DB::transaction(function () use ($run, $result, $terminal, $settled, $observations): void {
                    $site = Site::lockForUpdate()->findOrFail($run->site_id);
                    $currentRun = SiteSyncRun::lockForUpdate()->findOrFail($run->id);
                    abort_if($site->emergency_stop_requested_at !== null
                        || $currentRun->operation_generation !== $run->operation_generation, 409);
                    if ($currentRun->cancel_requested && $result['state'] === 'succeeded') {
                        $currentRun->update(['state' => 'unknown', 'error' => Copy::text('messages.sites.synchronization.service.ssh-revocation-waits-for-sync-cancellation'), 'finished_at' => null]);
                        $run->setRawAttributes($currentRun->getAttributes(), true);

                        return;
                    }
                    foreach ($observations as $id => $observed) {
                        $current = SiteEnvironment::lockForUpdate()->findOrFail($id);
                        abort_unless($current->worker_action_pending === 'sync:'.$run->id, 409);
                        $current->update(['worker_action_pending' => null, 'status' => $observed['status'], 'error' => $observed['error'],
                            'status_checked_at' => now(), 'status_check_error' => null, 'status_revision' => $current->status_revision + 1]);
                    }
                    $currentRun->update([
                        'state' => $terminal && ! $settled ? 'unknown' : $result['state'],
                        'ssh_restored' => $settled,
                        'error' => $terminal && ! $settled
                            ? ($result['error'] ?? Copy::text('messages.shared.runtime.sync-cleanup-unconfirmed'))
                            : $result['error'],
                        'finished_at' => $terminal && $settled ? now() : null,
                        'phase' => $terminal ? $result['state'] : 'synchronizing',
                    ]);
                    $run->setRawAttributes($currentRun->getAttributes(), true);
                });

                return $run;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.synchronization.service.this-synchronization-is-still-being-processed'), previous: $exception);
        }
    }

    /**
     * Resolve and verify the worker-local group for a native synchronization.
     *
     * @param  Collection<int, SiteEnvironment>  $members  Approved site placements in creation order.
     * @param  SiteEnvironment  $source  Synchronization source.
     * @param  SiteEnvironment  $destination  Synchronization destination.
     * @return SiteEnvironment The worker-local root.
     */
    private function localGroupRoot(Collection $members, SiteEnvironment $source, SiteEnvironment $destination): SiteEnvironment
    {
        abort_unless($source->worker_connection_id === $destination->worker_connection_id, 409);
        $group = $members->where('worker_connection_id', $source->worker_connection_id)->values();
        $root = $group->first();
        abort_unless($root !== null, 409);
        if ($root->id !== $members->first()->id) {
            $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($root);
            foreach ($group as $member) {
                $observed = $worker->getSite($member->worker_site_slug);
                abort_unless(($observed['theme_slug'] ?? null) === $root->site->slug
                    && ($observed['environment'] ?? null) === $member->name
                    && ($observed['source_site_slug'] ?? '') === ($member->id === $root->id ? '' : $root->worker_site_slug)
                    && $observed['url'] === $member->url && $observed['port'] === $member->port, 409);
            }
        }

        return $root;
    }

    /**
     * Revalidate a local sync when other site environments are on assigned workers.
     *
     * @param  SiteSyncRun  $run  Original approved synchronization.
     * @return void
     */
    private function assertLocalSyncPlacement(SiteSyncRun $run): void
    {
        $this->assertSyncGeneration($run, $run->operation_generation);
        $current = SiteSyncRun::findOrFail($run->id);
        $members = SiteEnvironment::where('site_id', $run->site_id)->orderBy('id')->get();
        $site = Site::findOrFail($run->site_id);
        $source = $members->firstWhere('name', $run->source);
        $destination = $members->firstWhere('name', $run->destination);
        $root = $members->first();
        abort_unless($root && $source && $destination && $site->organization_id !== null && ! $site->reserve_all_environments
            && $current->source === $run->source && $current->destination === $run->destination
            && $current->selection === $run->selection && $current->placement === $run->placement
            && $source->worker_connection_id === $destination->worker_connection_id
            && $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $run->placement
            && $members->every(fn ($member) => $member->worker_claim_confirmed && ! $member->worker_deletion_pending
                && $member->worker_action_pending === 'sync:'.$run->id), 409);
        $workerIds = $members->pluck('worker_connection_id')->unique()->all();
        abort_unless($site->organization->workerAssignments()->whereIn('worker_connection_id', $workerIds)
            ->distinct()->count('worker_connection_id') === count($workerIds), 409);
        $this->localGroupRoot($members, $source, $destination);
    }

    /**
     * Advance a distributed selective synchronization without repeating an uncertain mutation.
     *
     * @param  SiteSyncRun  $run  Durable approved operation.
     * @param  Collection<int, SiteEnvironment>  $members  Confirmed immutable placements.
     * @param  SiteEnvironment  $source  Approved source endpoint.
     * @param  SiteEnvironment  $destination  Approved destination endpoint.
     * @param  bool  $inspectOnly  Do not initiate new worker operations.
     * @return SiteSyncRun Current operation state.
     */
    private function reconcileDistributed(SiteSyncRun $run, Collection $members, SiteEnvironment $source, SiteEnvironment $destination, bool $inspectOnly): SiteSyncRun
    {
        $site = $source->site;
        abort_unless($site->organization_id !== null && ! $site->reserve_all_environments, 409);
        $workerIds = [$source->worker_connection_id, $destination->worker_connection_id];
        abort_unless($site->organization->workerAssignments()->whereIn('worker_connection_id', $workerIds)->distinct()->count('worker_connection_id') === 2, 409);
        $operations = app(SiteEnvironmentOperations::class);
        $from = $operations->workerForIndividual($source);
        $to = $operations->workerForIndividual($destination);
        $sourceFence = $this->distributedFence($run, $source, $destination, 'source');
        $destinationFence = $this->distributedFence($run, $source, $destination, 'destination');
        $check = fn () => $this->assertDistributedSyncActive($run, $inspectOnly);
        if ($run->cancel_requested) {
            return $this->cancelDistributed($run, $members, $source, $destination, $from, $to, $sourceFence, $destinationFence);
        }
        $check();
        if ($run->phase === 'safety_backup') {
            if ($inspectOnly) {
                return $run;
            }
            foreach ([[$from, $source, $sourceFence], [$to, $destination, $destinationFence]] as [$worker, $environment, $fence]) {
                $status = $worker->distributedSyncFence($environment->worker_site_slug, $fence, 'fence');
                $check();
                abort_unless($status['state'] === 'held', 409, Copy::text('messages.shared.guards.the-worker-has-not-confirmed-this-operation'));
            }
            $backup = app(SiteBackups::class)->reconcile(SiteBackup::findOrFail($run->safety_backup_id), $destinationFence);
            $check();
            if (in_array($backup->state, ['failed', 'unknown'], true)) {
                return $this->failDistributedSync($run, Copy::text('messages.sites.synchronization.service.the-destination-safety-backup-did-not-complete'));
            }
            if ($backup->state !== 'ready') {
                return $run;
            }
            $stream = app(SiteBackups::class)->openVerified($backup);
            fclose($stream);
            $check();
            $this->advanceSync($run, ['state' => 'running', 'phase' => 'exporting']);
        }
        if ($run->phase === 'exporting') {
            $status = $from->distributedSyncProgress($source->worker_site_slug, $sourceFence, $inspectOnly ? 'status' : 'export');
            $check();
            if ($status['state'] === 'failed') {
                return $this->failDistributedSync($run, $status['error']
                    ?? Copy::text('messages.shared.guards.the-worker-has-not-confirmed-this-operation'));
            }
            abort_if($status['resolved'] || $status['cancel_requested'], 409);
            if ($status['phase'] !== 'exported') {
                return $run;
            }
            if ($inspectOnly) {
                return $run;
            }
            $this->advanceSync($run, ['phase' => 'transferring']);
        }
        if ($run->phase === 'transferring') {
            $status = $to->distributedSyncProgress($destination->worker_site_slug, $destinationFence, 'status');
            $check();
            if ($status['state'] === 'failed') {
                return $this->failDistributedSync($run, $status['error']
                    ?? Copy::text('messages.shared.guards.the-worker-has-not-confirmed-this-operation'));
            }
            abort_if($status['resolved'] || $status['cancel_requested'], 409);
            if ($status['phase'] === 'fenced' && ! $inspectOnly) {
                $export = $from->distributedSyncProgress($source->worker_site_slug, $sourceFence, 'status');
                $check();
                abort_unless($export['state'] === 'running' && $export['phase'] === 'exported'
                    && ! $export['resolved'] && ! $export['cancel_requested'], 409);
                app(SiteBackups::class)->transferDistributedSync($from, $to, $source->worker_site_slug, $destination->worker_site_slug,
                    $run->id, $export['size'], $export['sha256'], $check);
                $check();
                $status = $to->distributedSyncProgress($destination->worker_site_slug, $destinationFence, 'status');
                $check();
            }
            if ($status['phase'] !== 'received' || $inspectOnly) {
                return $run;
            }
            $this->assertDistributedSyncReceipt($run, $source, $from, $sourceFence, $status);
            $check();
            $this->advanceSync($run, ['phase' => 'importing']);
        }
        if ($run->phase === 'importing') {
            $receipt = $to->distributedSyncProgress($destination->worker_site_slug, $destinationFence, 'status');
            $check();
            if ($receipt['state'] === 'failed') {
                return $this->failDistributedSync($run, $receipt['error']
                    ?? Copy::text('messages.shared.guards.the-worker-has-not-confirmed-this-operation'));
            }
            abort_if($receipt['resolved'] || $receipt['cancel_requested'], 409);
            $this->assertDistributedSyncReceipt($run, $source, $from, $sourceFence, $receipt);
            $check();
            $status = $to->distributedSyncProgress($destination->worker_site_slug, $destinationFence, $inspectOnly ? 'status' : 'import');
            $check();
            if ($status['state'] === 'failed') {
                return $this->failDistributedSync($run, $status['error']
                    ?? Copy::text('messages.shared.guards.the-worker-has-not-confirmed-this-operation'));
            }
            abort_if($status['resolved'] || $status['cancel_requested'], 409);
            if ($status['state'] !== 'succeeded' || $inspectOnly) {
                return $run;
            }
            $this->advanceSync($run, ['phase' => 'releasing']);
        }
        if ($run->phase === 'releasing' && ! $inspectOnly) {
            $observations = [];
            foreach ($members as $member) {
                $observed = $operations->workerForIndividual($member)->getSite($member->worker_site_slug);
                $check();
                abort_unless($observed['url'] === $member->url && $observed['port'] === $member->port
                    && in_array($observed['status'], ['ready', 'stopped', 'removed', 'failed'], true)
                    && (! in_array($member->name, [$run->source, $run->destination], true) || $observed['status'] === 'ready'), 409);
                $observations[$member->id] = $observed;
            }
            $to->distributedSyncFence($destination->worker_site_slug, $destinationFence, 'release');
            $check();
            $from->distributedSyncFence($source->worker_site_slug, $sourceFence, 'release');
            $check();
            $this->finishDistributedSync($run, $observations, 'succeeded', null);
            $this->cleanupDistributedBackup($run);
        }

        return $run;
    }

    /**
     * Compare the destination receipt with the still-fenced source export.
     *
     * @param  SiteSyncRun  $run  Approved operation.
     * @param  SiteEnvironment  $source  Approved source endpoint.
     * @param  AerisWorker  $worker  Source worker.
     * @param  array<string, mixed>  $fence  Approved source fence.
     * @param  array<string, mixed>  $receipt  Destination bundle receipt.
     * @return void
     */
    private function assertDistributedSyncReceipt(SiteSyncRun $run, SiteEnvironment $source, AerisWorker $worker, array $fence, array $receipt): void
    {
        $export = $worker->distributedSyncProgress($source->worker_site_slug, $fence, 'status');
        $this->assertDistributedSyncPlacement($run);
        abort_unless($export['state'] === 'running' && $export['phase'] === 'exported'
            && ! $export['resolved'] && ! $export['cancel_requested']
            && $receipt['size'] === $export['size'] && ($receipt['sha256'] ?? null) === $export['sha256'], 409);
    }

    /**
     * Construct the exact worker-side immutable fence identity.
     *
     * @param  SiteSyncRun  $run  Approved operation.
     * @param  SiteEnvironment  $source  Source endpoint.
     * @param  SiteEnvironment  $destination  Destination endpoint.
     * @param  string  $role  Local worker role.
     * @return array<string, mixed> Worker fence request.
     */
    private function distributedFence(SiteSyncRun $run, SiteEnvironment $source, SiteEnvironment $destination, string $role): array
    {
        return ['operation_id' => $run->id, 'role' => $role, 'source' => $run->source, 'destination' => $run->destination,
            'source_slug' => $source->worker_site_slug, 'destination_slug' => $destination->worker_site_slug, 'selection' => $run->selection];
    }

    /**
     * Cancel both workers before clearing portal reservations.
     *
     * @param  SiteSyncRun  $run  Durable canceled operation.
     * @param  Collection<int, SiteEnvironment>  $members  Confirmed placements.
     * @param  SiteEnvironment  $source  Approved source endpoint.
     * @param  SiteEnvironment  $destination  Approved destination endpoint.
     * @param  AerisWorker  $from  Source worker.
     * @param  AerisWorker  $to  Destination worker.
     * @param  array<string, mixed>  $sourceFence  Immutable source fence.
     * @param  array<string, mixed>  $destinationFence  Immutable destination fence.
     * @return SiteSyncRun Canceled or inspection-required operation.
     */
    private function cancelDistributed(SiteSyncRun $run, Collection $members, SiteEnvironment $source, SiteEnvironment $destination,
        AerisWorker $from, AerisWorker $to, array $sourceFence, array $destinationFence): SiteSyncRun
    {
        $this->assertDistributedSyncPlacement($run);
        $statuses = [];
        foreach ([[$from, $source, $sourceFence], [$to, $destination, $destinationFence]] as [$worker, $environment, $fence]) {
            $statuses[] = $worker->distributedSyncFence($environment->worker_site_slug, $fence, 'cancel');
            $this->assertDistributedSyncPlacement($run);
        }
        $backup = $this->inspectCanceledDistributedBackup($run, $destinationFence, $statuses[1]);
        if (! in_array($backup->state, ['ready', 'failed'], true)) {
            return $run;
        }
        if (collect($statuses)->contains(fn ($status) => $status['state'] === 'inspection_required')) {
            return $this->failDistributedSync($run, Copy::text('messages.sites.synchronization.service.released-after-operator-inspection-synchronization-was-not'));
        }
        if ($run->phase === 'releasing') {
            return $this->failDistributedSync($run, Copy::text('messages.shared.guards.the-worker-has-not-confirmed-this-operation'));
        }
        if ($statuses[1]['state'] === 'held') {
            $destinationStatus = $to->distributedSyncProgress($destination->worker_site_slug, $destinationFence, 'status');
            $this->assertDistributedSyncPlacement($run);
            if (in_array($destinationStatus['state'], ['succeeded', 'failed'], true)) {
                return $this->failDistributedSync($run, $destinationStatus['error']
                    ?? Copy::text('messages.shared.guards.the-worker-has-not-confirmed-this-operation'));
            }
        }
        $operations = app(SiteEnvironmentOperations::class);
        $observations = [];
        foreach ($members as $member) {
            $observed = $operations->workerForIndividual($member)->getSite($member->worker_site_slug);
            $this->assertDistributedSyncPlacement($run);
            abort_unless($observed['url'] === $member->url && $observed['port'] === $member->port
                && in_array($observed['status'], ['ready', 'stopped', 'removed', 'failed'], true), 409);
            $observations[$member->id] = $observed;
        }
        $to->distributedSyncFence($destination->worker_site_slug, $destinationFence, 'release');
        $this->assertDistributedSyncPlacement($run);
        $from->distributedSyncFence($source->worker_site_slug, $sourceFence, 'release');
        $this->assertDistributedSyncPlacement($run);
        $this->finishDistributedSync($run, $observations, 'cancelled',
            Copy::text('messages.sites.synchronization.service.released-after-operator-inspection-synchronization-was-not'));
        $this->cleanupDistributedBackup($run);

        return $run;
    }

    /**
     * Release both inspected worker fences after verifying all portal placements.
     *
     * @param  SiteSyncRun  $run  Failed or uncertain approved operation.
     * @param  Collection<int, SiteEnvironment>  $members  Confirmed placements.
     * @param  SiteEnvironment  $source  Approved source endpoint.
     * @param  SiteEnvironment  $destination  Approved destination endpoint.
     * @return void
     */
    private function releaseDistributed(SiteSyncRun $run, Collection $members, SiteEnvironment $source, SiteEnvironment $destination): void
    {
        $site = $source->site;
        abort_unless($site->organization_id !== null && ! $site->reserve_all_environments, 409);
        $workerIds = [$source->worker_connection_id, $destination->worker_connection_id];
        abort_unless($site->organization->workerAssignments()->whereIn('worker_connection_id', $workerIds)->distinct()->count('worker_connection_id') === 2, 409);
        $operations = app(SiteEnvironmentOperations::class);
        $from = $operations->workerForIndividual($source);
        $to = $operations->workerForIndividual($destination);
        $sourceFence = $this->distributedFence($run, $source, $destination, 'source');
        $destinationFence = $this->distributedFence($run, $source, $destination, 'destination');
        $this->assertDistributedSyncPlacement($run);
        $from->distributedSyncFence($source->worker_site_slug, $sourceFence, 'cancel');
        $this->assertDistributedSyncPlacement($run);
        $destinationStatus = $to->distributedSyncFence($destination->worker_site_slug, $destinationFence, 'cancel');
        $this->assertDistributedSyncPlacement($run);
        $backup = $this->inspectCanceledDistributedBackup($run, $destinationFence, $destinationStatus);
        abort_unless(in_array($backup->state, ['ready', 'failed'], true), 409, Copy::text('messages.shared.guards.settle-the-destination-safety-backup-before-releasing'));
        $observations = [];
        foreach ($members as $member) {
            $observed = $operations->workerForIndividual($member)->getSite($member->worker_site_slug);
            $this->assertDistributedSyncPlacement($run);
            abort_unless($observed['url'] === $member->url && $observed['port'] === $member->port
                && in_array($observed['status'], ['ready', 'stopped', 'failed'], true), 409);
            $observations[$member->id] = $observed;
        }
        $to->distributedSyncFence($destination->worker_site_slug, $destinationFence, 'release', true);
        $this->assertDistributedSyncPlacement($run);
        $from->distributedSyncFence($source->worker_site_slug, $sourceFence, 'release', true);
        $this->assertDistributedSyncPlacement($run);
        $this->finishDistributedSync($run, $observations, 'cancelled',
            Copy::text('messages.sites.synchronization.service.released-after-operator-inspection-synchronization-was-not'));
        $this->cleanupDistributedBackup($run);
    }

    /**
     * Settle an existing safety backup without starting new work after cancellation.
     *
     * @param  SiteSyncRun  $run  Canceled approved operation.
     * @param  array<string, mixed>  $fence  Approved destination fence.
     * @param  array<string, mixed>  $status  Destination's durable cancellation receipt.
     * @return SiteBackup Observed or explicitly unstarted backup.
     */
    private function inspectCanceledDistributedBackup(SiteSyncRun $run, array $fence, array $status): SiteBackup
    {
        $backup = SiteBackup::findOrFail($run->safety_backup_id);
        if ($status['safety_backup_missing']) {
            abort_unless($status['safety_backup_id'] === '' || $status['safety_backup_id'] === $backup->id, 409);

            return DB::transaction(function () use ($run, $backup): SiteBackup {
                $site = Site::lockForUpdate()->findOrFail($run->site_id);
                $currentRun = SiteSyncRun::lockForUpdate()->findOrFail($run->id);
                $current = SiteBackup::lockForUpdate()->findOrFail($backup->id);
                abort_if($site->emergency_stop_requested_at !== null
                    || $currentRun->operation_generation !== $run->operation_generation
                    || $currentRun->safety_backup_id !== $backup->id, 409);
                abort_unless($current->reservation_action === 'sync:'.$run->id
                    && ($current->state === 'queued' || ($current->state === 'failed' && $current->phase === 'not_started')), 409);
                if ($current->state === 'queued') {
                    $current->update(['state' => 'failed', 'phase' => 'not_started', 'finished_at' => now(),
                        'error' => Copy::text('messages.sites.backups.service.cancelled-before-snapshot-started')]);
                }

                return $current;
            });
        }
        abort_unless($status['safety_backup_id'] === $backup->id, 409);
        if (in_array($backup->state, ['queued', 'running', 'transferring'], true)) {
            $backup = app(SiteBackups::class)->reconcile($backup, $fence, inspectOnly: true);
            $this->assertDistributedSyncPlacement($run);
        }

        return $backup;
    }

    /**
     * Remove the worker snapshot after both synchronization fences are released.
     *
     * @param  SiteSyncRun  $run  Settled approved operation.
     * @return void
     */
    private function cleanupDistributedBackup(SiteSyncRun $run): void
    {
        $backup = SiteBackup::findOrFail($run->safety_backup_id);
        try {
            app(SiteBackups::class)->cleanupSettledSyncWorkerCopy($backup);
        } catch (RuntimeException $exception) {
            report($exception);
        }
    }

    /**
     * Prevent stale, canceled, or emergency-stopped transfers from advancing.
     *
     * @param  SiteSyncRun  $run  Original generation and placement.
     * @param  bool  $inspectOnly  Permit inspection of an unknown operation.
     * @return void
     */
    private function assertDistributedSyncActive(SiteSyncRun $run, bool $inspectOnly = false): void
    {
        $this->assertDistributedSyncPlacement($run);
        $current = SiteSyncRun::findOrFail($run->id);
        abort_if($current->cancel_requested
            || ! in_array($current->state, $inspectOnly ? ['queued', 'running', 'unknown'] : ['queued', 'running'], true), 409);
    }

    /**
     * Revalidate the approved placements and organization assignments between worker requests.
     *
     * @param  SiteSyncRun  $run  Original approved operation.
     * @return void
     */
    private function assertDistributedSyncPlacement(SiteSyncRun $run): void
    {
        $this->assertSyncGeneration($run, $run->operation_generation);
        $current = SiteSyncRun::findOrFail($run->id);
        abort_if($current->site_id !== $run->site_id || $current->source !== $run->source || $current->destination !== $run->destination
            || $current->selection !== $run->selection || $current->placement !== $run->placement
            || $current->safety_backup_id !== $run->safety_backup_id, 409);
        $members = SiteEnvironment::where('site_id', $run->site_id)->orderBy('id')->get();
        abort_unless($members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $run->placement
            && $members->every(fn ($member) => $member->worker_claim_confirmed && ! $member->worker_deletion_pending
                && $member->worker_action_pending === 'sync:'.$run->id), 409);
        $source = $members->firstWhere('name', $run->source);
        $destination = $members->firstWhere('name', $run->destination);
        $site = Site::findOrFail($run->site_id);
        abort_unless($source && $destination && $source->worker_connection_id !== $destination->worker_connection_id
            && $source->worker_claim_confirmed && $destination->worker_claim_confirmed
            && ! $source->worker_deletion_pending && ! $destination->worker_deletion_pending
            && $site->organization_id !== null && ! $site->reserve_all_environments, 409);
        $backup = SiteBackup::findOrFail($run->safety_backup_id);
        abort_unless($backup->site_id === $site->id && $backup->organization_id === $site->organization_id
            && $backup->site_environment_id === $destination->id && $backup->environment === $destination->name
            && $backup->worker_connection_id === $destination->worker_connection_id
            && $backup->worker_site_slug === $destination->worker_site_slug
            && $backup->reservation_action === 'sync:'.$run->id, 409);
        $workerIds = $members->pluck('worker_connection_id')->unique()->all();
        abort_unless($site->organization->workerAssignments()->whereIn('worker_connection_id', $workerIds)
            ->distinct()->count('worker_connection_id') === count($workerIds), 409);
    }

    /**
     * Retain both worker fences after a reported transfer failure.
     *
     * @param  SiteSyncRun  $run  Approved operation.
     * @param  string  $error  Public worker failure.
     * @return SiteSyncRun Failed operation awaiting inspection.
     */
    private function failDistributedSync(SiteSyncRun $run, string $error): SiteSyncRun
    {
        $this->advanceSync($run, ['state' => 'failed', 'phase' => 'failed', 'error' => $error, 'finished_at' => now()]);

        return $run;
    }

    /**
     * Record confirmed endpoint observations after both fences are released.
     *
     * @param  SiteSyncRun  $run  Approved operation.
     * @param  array<int, array<string, mixed>>  $observations  Confirmed worker site states.
     * @param  string  $state  Final public state.
     * @param  string|null  $error  Final public explanation.
     * @return void
     */
    private function finishDistributedSync(SiteSyncRun $run, array $observations, string $state, ?string $error): void
    {
        DB::transaction(function () use ($run, $observations, $state, $error): void {
            $site = Site::lockForUpdate()->findOrFail($run->site_id);
            $currentRun = SiteSyncRun::lockForUpdate()->findOrFail($run->id);
            abort_if($site->emergency_stop_requested_at !== null || $currentRun->operation_generation !== $run->operation_generation
                || $currentRun->source !== $run->source || $currentRun->destination !== $run->destination
                || $currentRun->selection !== $run->selection || $currentRun->placement !== $run->placement
                || ($state === 'succeeded' && $currentRun->cancel_requested), 409);
            $this->assertDistributedSyncPlacement($run);
            $members = SiteEnvironment::where('site_id', $run->site_id)->orderBy('id')->lockForUpdate()->get();
            abort_unless($members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $run->placement
                && $members->count() === count($observations)
                && $members->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id
                    && array_key_exists($member->id, $observations)), 409);
            foreach ($members as $current) {
                $observed = $observations[$current->id];
                $current->update(['worker_action_pending' => null, 'status' => $observed['status'], 'error' => $observed['error'],
                    'status_checked_at' => now(), 'status_check_error' => null, 'status_revision' => $current->status_revision + 1]);
            }
            $currentRun->update(['state' => $state, 'phase' => $state, 'ssh_restored' => true, 'error' => $error, 'finished_at' => now()]);
            $run->setRawAttributes($currentRun->getAttributes(), true);
        });
    }

    private function assertSyncGeneration(SiteSyncRun $run, ?int $generation): void
    {
        $current = SiteSyncRun::findOrFail($run->id);
        abort_if($run->operation_generation !== $generation || $current->operation_generation !== $generation
            || Site::whereKey($run->site_id)->whereNotNull('emergency_stop_requested_at')->exists(), 409);
    }

    private function advanceSync(SiteSyncRun $run, array $attributes): void
    {
        DB::transaction(function () use ($run, $attributes): void {
            $site = Site::lockForUpdate()->findOrFail($run->site_id);
            $current = SiteSyncRun::lockForUpdate()->findOrFail($run->id);
            abort_if($site->emergency_stop_requested_at !== null || $current->operation_generation !== $run->operation_generation, 409);
            $current->update($attributes);
            $run->setRawAttributes($current->getAttributes(), true);
        });
    }
}
