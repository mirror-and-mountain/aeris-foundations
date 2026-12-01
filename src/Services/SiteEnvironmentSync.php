<?php

namespace MM\Aeris\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteSyncRun;
use RuntimeException;

class SiteEnvironmentSync
{
    /**
     * Reserve a single approved synchronization after checking its SSH prerequisites.
     *
     * @param  Site  $site  The authorized collection.
     * @param  string  $source  The source environment name.
     * @param  string  $destination  The destination environment name.
     * @param  bool  $temporarySsh  Permission to enable disabled endpoints temporarily.
     * @return SiteSyncRun The durable queued operation, containing no credentials.
     */
    public function queue(Site $site, string $source, string $destination, bool $temporarySsh): SiteSyncRun
    {
        try {
            return Cache::lock('site-automation:'.$site->id, 240)->block(5, function () use ($site, $source, $destination, $temporarySsh): SiteSyncRun {
                $site = $site->fresh();
                abort_unless($site->developmentEnvironment !== null, 409, 'The development environment is missing.');
                if (SiteSyncRun::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown'])->exists()) {
                    throw new RuntimeException('Resolve the active or unconfirmed sync before starting another operation.');
                }
                if ($site->sync_applied_at === null || $site->sync_error !== null) {
                    throw ValidationException::withMessages(['sync' => 'Apply the current synchronization policy before running a sync.']);
                }
                $operations = app(SiteEnvironmentOperations::class);
                $disabled = [];
                foreach ([$source, $destination] as $name) {
                    $environment = $site->environments()->where('name', $name)->firstOrFail();
                    $operations->assertIdle($environment);
                    abort_unless($environment->status === 'ready', 409, 'Both environments must be running.');
                    $status = $operations->workerFor($environment)->ssh($environment->worker_site_slug);
                    if (! $status['enabled']) {
                        $disabled[] = ucfirst($name);
                    }
                }
                if ($disabled !== [] && ! $temporarySsh) {
                    throw ValidationException::withMessages(['temporary_ssh' => 'SSH is disabled on '.implode(' and ', $disabled).'. Explicitly permit temporary SSH access to run this sync; those endpoints will be disabled again afterward.']);
                }
                $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => $source, 'destination' => $destination, 'temporary_ssh' => $temporarySsh]);
                RunSiteEnvironmentSync::dispatch($run->id)->afterCommit();

                return $run;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('Another site automation operation is running. Please retry.', previous: $exception);
        }
    }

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
                    $root = $environment->site->developmentEnvironment;
                    abort_unless($root !== null, 409, 'The development environment is missing.');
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
            throw new RuntimeException('Another site automation operation is running. Please retry SSH revocation.', previous: $exception);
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
        try {
            return Cache::lock('site-sync:'.$run->site_id, 180)->block(5, function () use ($run, $restore, $inspectOnly): SiteSyncRun {
                $run = $run->fresh();
                $site = Site::findOrFail($run->site_id);
                $operations = app(SiteEnvironmentOperations::class);
                $root = $site->developmentEnvironment;
                abort_unless($root !== null, 409, 'The development environment is missing.');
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
                    'error' => $uncertain ? 'The worker has not confirmed restoration of temporary SSH. Inspect the operation and retry restoring its original SSH state.' : $result['error'],
                    'finished_at' => $terminal && ! $uncertain ? now() : null,
                ]);

                return $run;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('Another site synchronization operation is running. Please retry.', previous: $exception);
        }
    }
}
