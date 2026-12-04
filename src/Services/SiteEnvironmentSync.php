<?php

namespace MM\Aeris\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Support\Copy;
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
        try {
            $runs = Cache::lock('site-sync:'.$environment->site_id, 180)->block(5, function () use ($environment) {
                $operations = app(SiteEnvironmentOperations::class);
                $operations->assertIdle($environment->fresh());
                $runs = SiteSyncRun::where('site_id', $environment->site_id)
                    ->whereIn('state', ['queued', 'running', 'unknown'])
                    ->where(fn ($query) => $query->where('source', $environment->name)->orWhere('destination', $environment->name))->get();
                foreach ($runs as $run) {
                    $run->update(['cancel_requested' => true]);
                }
                try {
                    $root = $environment->site->rootEnvironment;
                    abort_unless($root !== null, 409, Copy::text('messages.guards.the-development-environment-is-missing-8bc050c'));
                    $worker = $operations->workerFor($root);
                    foreach ($runs as $run) {
                        $worker->cancelEnvironmentSync($root->worker_site_slug, $run->id, $run->source, $run->destination);
                    }
                } finally {
                    Cache::lock('site-automation:'.$environment->site_id, 240)->block(5,
                        fn () => $operations->workerFor($environment)->disableSsh($environment->worker_site_slug));
                }

                return $runs;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-environment-sync.another-site-automation-operation-is-running-please-19ad7e8'), previous: $exception);
        }
        foreach ($runs as $run) {
            $this->reconcile($run, inspectOnly: true);
        }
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
                $current = $run->fresh();
                abort_unless($current->selection !== null && $current->state === 'unknown', 409);
                $current->update(['state' => 'queued', 'error' => null, 'finished_at' => null]);
                try {
                    RunSiteEnvironmentSync::dispatch($current->id)->afterCommit();
                } catch (Throwable $exception) {
                    report($exception);
                    $current->update(['state' => 'unknown', 'error' => Copy::text('messages.site-environment-sync.monitoring-could-not-be-queued-the-original-31f95b2')]);
                    throw new RuntimeException(Copy::text('messages.site-environment-sync.monitoring-could-not-be-resumed-2a2644e'), previous: $exception);
                }
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-environment-sync.this-synchronization-is-still-being-processed-67bc8a2'), previous: $exception);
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
                abort_unless($run->selection !== null && in_array($run->state, ['failed', 'unknown'], true), 409);
                $backup = SiteBackup::findOrFail($run->safety_backup_id);
                abort_unless(in_array($backup->state, ['ready', 'failed'], true), 409, Copy::text('messages.guards.settle-the-destination-safety-backup-before-releasing-475842b'));
                $members = SiteEnvironment::where('site_id', $run->site_id)->orderBy('id')->get();
                abort_unless($members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $run->placement
                    && $members->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id), 409);
                $worker = app(SiteEnvironmentOperations::class)->workerFor($members->first());
                $status = $worker->cancelEnvironmentSync($members->first()->worker_site_slug, $run->id, $run->source, $run->destination);
                abort_unless(in_array($status['state'], ['failed', 'succeeded'], true) && $status['ssh_restored'], 409, Copy::text('messages.guards.the-worker-has-not-confirmed-this-operation-ecb627e'));
                $observations = [];
                foreach ($members as $member) {
                    $observed = $worker->getSite($member->worker_site_slug);
                    abort_unless(in_array($observed['status'], ['ready', 'stopped', 'failed'], true)
                        && $observed['url'] === $member->url && $observed['port'] === $member->port, 409);
                    $observations[$member->id] = $observed;
                }
                DB::transaction(function () use ($run, $members, $observations): void {
                    foreach ($members as $member) {
                        $current = SiteEnvironment::lockForUpdate()->findOrFail($member->id);
                        abort_unless($current->worker_action_pending === 'sync:'.$run->id, 409);
                        $current->update(['worker_action_pending' => null, 'status' => $observations[$member->id]['status'],
                            'error' => $observations[$member->id]['error'], 'status_checked_at' => now(), 'status_check_error' => null,
                            'status_revision' => $current->status_revision + 1]);
                    }
                    $run->update(['state' => 'cancelled', 'phase' => 'released', 'finished_at' => now(),
                        'error' => Copy::text('messages.site-environment-sync.released-after-operator-inspection-synchronization-was-not-5a1e123')]);
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-environment-sync.this-synchronization-is-still-being-processed-67bc8a2'), previous: $exception);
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
                $run = $run->fresh();
                $site = Site::findOrFail($run->site_id);
                $operations = app(SiteEnvironmentOperations::class);
                $root = $site->rootEnvironment;
                abort_unless($root !== null, 409, Copy::text('messages.guards.the-development-environment-is-missing-8bc050c'));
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
                $run->update([
                    'state' => $uncertain ? 'unknown' : $result['state'],
                    'ssh_restored' => $result['ssh_restored'],
                    'error' => $uncertain ? Copy::text('messages.site-environment-sync.the-worker-has-not-confirmed-restoration-of-9a8a788') : $result['error'],
                    'finished_at' => $terminal && ! $uncertain ? now() : null,
                ]);

                return $run;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-environment-sync.another-site-synchronization-operation-is-running-please-8726407'), previous: $exception);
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
            throw ValidationException::withMessages(['sync' => Copy::text('messages.site-environment-sync.choose-different-environments-and-at-least-one-32b874b')]);
        }
        $queue = config('queue.default');
        if (! in_array(config('queue.connections.'.$queue.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$queue.'.retry_after') <= 1050) {
            throw new RuntimeException(Copy::text('messages.site-environment-sync.configure-a-database-or-redis-queue-with-718c086'));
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
                    abort_unless($root && $from && $to, 422, Copy::text('messages.guards.choose-two-existing-environments-2054efb'));
                    abort_unless($from->status === 'ready' && $to->status === 'ready', 409, Copy::text('messages.guards.start-both-environments-before-synchronizing-7df94df'));
                    abort_unless($members->every(fn ($member) => $member->worker_connection_id === $root->worker_connection_id), 409);
                    $operations->assertThemeEditingClosed($current);
                    $worker = $operations->workerFor($root);
                    $worker->checkSelectiveSyncSupport();
                    $worker->checkRecoverySupport();
                    if ($selection['tables'] !== []) {
                        $available = $worker->databaseTables($from->worker_site_slug);
                        if (array_diff($selection['tables'], $available) !== []) {
                            throw ValidationException::withMessages(['tables' => Copy::text('messages.site-environment-sync.the-source-tables-changed-reload-the-table-e49f4b2')]);
                        }
                    }
                    $run = SiteSyncRun::create([
                        'site_id' => $current->id, 'source' => $source, 'destination' => $destination,
                        'selection' => $selection, 'phase' => 'safety_backup', 'temporary_ssh' => false,
                        'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all(),
                    ]);
                    $current->environments()->update(['worker_action_pending' => 'sync:'.$run->id, 'status_revision' => DB::raw('status_revision + 1')]);
                    $backup = app(SiteBackups::class)->reserveForSync($to->fresh(), $run);
                    $run->update(['safety_backup_id' => $backup->id]);
                    DB::afterCommit(function () use ($run): void {
                        try {
                            RunSiteEnvironmentSync::dispatch($run->id);
                        } catch (Throwable $exception) {
                            report($exception);
                            $run->update(['state' => 'unknown', 'error' => Copy::text('messages.site-environment-sync.synchronization-could-not-be-queued-contact-support-781dec6')]);
                        }
                    });

                    return $run;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-environment-sync.another-site-operation-is-running-please-retry-c898053'), previous: $exception);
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
                $run = $run->fresh();
                if (! in_array($run->state, ['queued', 'running', 'unknown'], true)) {
                    return $run;
                }
                if (! $inspectOnly && $run->state === 'unknown') {
                    $run->update(['state' => 'queued', 'error' => null]);
                }
                $members = SiteEnvironment::where('site_id', $run->site_id)->orderBy('id')->get();
                abort_unless($members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $run->placement
                    && $members->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id), 409);
                $worker = app(SiteEnvironmentOperations::class)->workerFor($members->first());
                if ($run->phase === 'safety_backup') {
                    $backup = SiteBackup::findOrFail($run->safety_backup_id);
                    $backup = app(SiteBackups::class)->reconcile($backup);
                    if (in_array($backup->state, ['failed', 'unknown'], true)) {
                        $run->update(['state' => 'failed', 'error' => Copy::text('messages.site-environment-sync.the-destination-safety-backup-did-not-complete-3bc7d73'), 'finished_at' => now()]);

                        return $run;
                    }
                    if ($backup->state !== 'ready') {
                        return $run;
                    }
                    $stream = app(SiteBackups::class)->openVerified($backup);
                    fclose($stream);
                    $run->update(['phase' => 'synchronizing']);
                }
                $root = $members->first();
                $result = $inspectOnly
                    ? $worker->environmentSyncStatus($root->worker_site_slug, $run->id)
                    : $worker->startSelectiveEnvironmentSync($root->worker_site_slug, $run->id, $run->source, $run->destination, $run->selection);
                $terminal = in_array($result['state'], ['succeeded', 'failed'], true);
                $settled = $result['ssh_restored'];
                $observations = [];
                if ($result['state'] === 'succeeded' && $settled) {
                    foreach ($members as $member) {
                        $observed = $worker->getSite($member->worker_site_slug);
                        if ($observed['url'] !== $member->url || $observed['port'] !== $member->port
                            || ! in_array($observed['status'], ['ready', 'stopped', 'removed', 'failed'], true)
                            || (in_array($member->name, [$run->source, $run->destination], true) && $observed['status'] !== 'ready')) {
                            throw new RuntimeException(Copy::text('messages.site-environment-sync.the-worker-has-not-confirmed-the-original-3e4c7e1'));
                        }
                        $observations[$member->id] = $observed;
                    }
                }
                DB::transaction(function () use ($run, $result, $terminal, $settled, $observations): void {
                    foreach ($observations as $id => $observed) {
                        $current = SiteEnvironment::lockForUpdate()->findOrFail($id);
                        abort_unless($current->worker_action_pending === 'sync:'.$run->id, 409);
                        $current->update(['worker_action_pending' => null, 'status' => $observed['status'], 'error' => $observed['error'],
                            'status_checked_at' => now(), 'status_check_error' => null, 'status_revision' => $current->status_revision + 1]);
                    }
                    $run->update([
                        'state' => $terminal && ! $settled ? 'unknown' : $result['state'],
                        'ssh_restored' => $settled,
                        'error' => $terminal && ! $settled
                            ? ($result['error'] ?? Copy::text('messages.runtime.sync-cleanup-unconfirmed'))
                            : $result['error'],
                        'finished_at' => $terminal && $settled ? now() : null,
                        'phase' => $terminal ? $result['state'] : 'synchronizing',
                    ]);
                });

                return $run;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-environment-sync.this-synchronization-is-still-being-processed-67bc8a2'), previous: $exception);
        }
    }
}
