<?php

namespace MM\Aeris\Sites\Services;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Sites\Jobs\RunRuntimeUpgrade;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class RuntimeUpgrades
{
    /**
     * Commit an approved release and reserve every member before contacting the worker.
     *
     * @param  SiteEnvironment  $environment  Reviewed destination.
     * @param  array<string, mixed>  $candidate  Validated immutable worker release.
     * @param  array<string, mixed>  $source  Reviewed worker environment observation.
     * @param  string|null  $organizationId  Authorized ownership boundary.
     * @param  Closure  $authorize  Recheck the actor under database locks.
     * @return RuntimeUpgradeRun The durable reservation.
     */
    public function reserve(SiteEnvironment $environment, array $candidate, array $source, ?string $organizationId, Closure $authorize): RuntimeUpgradeRun
    {
        $this->assertQueueConfigured();

        return DB::transaction(function () use ($environment, $candidate, $source, $organizationId, $authorize): RuntimeUpgradeRun {
            $authorize();
            $site = Site::lockForUpdate()->findOrFail($environment->site_id);
            abort_unless($site->organization_id === $organizationId, 404);
            $members = $site->environments()->orderBy('id')->lockForUpdate()->get();
            $current = $members->firstWhere('id', $environment->id);
            $operations = app(SiteEnvironmentOperations::class);
            $operations->assertSyncIdle($site);
            abort_unless($current !== null && $current->worker_connection_id === $environment->worker_connection_id
                && $current->worker_site_slug === $environment->worker_site_slug
                && $current->url === $environment->url && $current->port === $environment->port
                && $current->status_revision === $environment->status_revision && $current->status === 'ready', 409);
            foreach ($members as $member) {
                $operations->assertIdle($member);
            }
            abort_unless(($source['slug'] ?? null) === $current->worker_site_slug
                && ($source['theme_slug'] ?? null) === $site->slug && ($source['environment'] ?? null) === $current->name
                && ($source['status'] ?? null) === 'ready' && ($source['url'] ?? null) === $current->url
                && ($source['port'] ?? null) === $current->port && ! ($source['is_demo'] ?? false)
                && is_string($source['runtime_reference'] ?? null) && is_string($source['runtime_version'] ?? null)
                && is_string($candidate['reference'] ?? null) && is_string($candidate['manifest']['version'] ?? null)
                && $source['runtime_reference'] !== $candidate['reference'], 409);
            if (! $this->databaseSeriesAtLeast($source['mariadb_series'] ?? null, $candidate['manifest']['mariadb_series'] ?? null)) {
                throw ValidationException::withMessages(['runtime' => Copy::text('messages.workers.runtime.upgrade-database-series')]);
            }
            $operations->assertThemeEditingClosed($site);
            $run = RuntimeUpgradeRun::create([
                'site_id' => $site->id, 'organization_id' => $organizationId, 'site_environment_id' => $current->id,
                'worker_connection_id' => $current->worker_connection_id, 'worker_site_slug' => $current->worker_site_slug,
                'version' => $candidate['manifest']['version'], 'reference' => $candidate['reference'],
                'previous_version' => $source['runtime_version'], 'previous_reference' => $source['runtime_reference'],
                'placement' => $this->placement($members), 'state' => 'reserved', 'phase' => 'reserved',
            ]);
            foreach ($members as $member) {
                $member->update(['worker_action_pending' => 'runtime:'.$run->id, 'status_revision' => $member->status_revision + 1]);
            }
            app(SiteBackups::class)->reserveForRuntimeUpgrade($run);

            return $run;
        });
    }

    /**
     * Monitor an approved runtime operation on the durable queue.
     *
     * @param  RuntimeUpgradeRun  $run  Approved operation.
     * @param  int  $userId  Actor whose access must still be valid before worker submission.
     * @return void
     */
    public function queue(RuntimeUpgradeRun $run, int $userId): void
    {
        $this->assertQueueConfigured();
        RunRuntimeUpgrade::dispatch($run->id, $userId)->afterCommit();
    }

    /**
     * Require a durable connection whose reservation outlives runtime and archive jobs.
     *
     * @return void
     */
    private function assertQueueConfigured(): void
    {
        $connection = config('queue.default');
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 1050) {
            throw new RuntimeException(Copy::text('messages.sites.backups.service.configure-a-database-or-redis-queue-with'));
        }
    }

    /**
     * Recheck an operation's actor rather than serializing browser credentials into a queue job.
     *
     * @param  int  $userId  Original actor.
     * @param  string|null  $organizationId  Expected owner.
     * @return Closure Authorization check inside operation transactions.
     */
    public function authorizeActor(int $userId, ?string $organizationId): Closure
    {
        return static function () use ($userId, $organizationId): void {
            $user = Models::user()::query()->lockForUpdate()->findOrFail($userId);
            if ($user->role !== PortalRole::SuperAdmin) {
                abort_unless($organizationId !== null && $user->role === PortalRole::OrganizationManager, 403);
                abort_unless($user->organizationAssignments()->where('organization_id', $organizationId)->lockForUpdate()->first() !== null, 404);
            }
            if ($organizationId !== null) {
                Models::organization()::query()->lockForUpdate()->findOrFail($organizationId);
            }
        };
    }

    /**
     * Submit the one approved operation after its portal reservation has committed.
     *
     * @param  RuntimeUpgradeRun  $run  Persisted operation.
     * @param  Closure  $authorize  Recheck the actor under locks.
     * @return RuntimeUpgradeRun Current state; ambiguous outcomes remain fenced.
     */
    public function start(RuntimeUpgradeRun $run, Closure $authorize): RuntimeUpgradeRun
    {
        return Cache::lock('runtime-upgrade:'.$run->id, 240)->block(5, function () use ($run, $authorize): RuntimeUpgradeRun {
            [$run, $environment] = $this->locked($run, authorize: $authorize);
            abort_unless($run->state === 'reserved', 409);
            try {
                $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($environment);
                app(SiteEnvironmentOperations::class)->assertThemeEditingClosed($environment->site);
                $observation = $worker->getSite($run->worker_site_slug);
                $this->assertObservation($run, $environment, $observation, $run->previous_reference, $run->previous_version);
            } catch (RuntimeException $exception) {
                report($exception);
                [$current] = $this->locked($run, fn (RuntimeUpgradeRun $current) => $current->update([
                    'error' => Copy::text('messages.workers.runtime.upgrade-preflight-failed'),
                ]));

                return $current;
            }
            [$run, $environment] = $this->locked($run, function (RuntimeUpgradeRun $current): void {
                abort_unless($current->state === 'reserved', 409);
                $current->update(['state' => 'submitted', 'phase' => 'submitting', 'error' => null]);
            }, $authorize);
            try {
                $status = $worker->startRuntimeUpgrade($run->worker_site_slug, $run->id, $run->version, $run->reference);

                return $this->acceptStatus($run, $environment, $worker, $status, $authorize);
            } catch (RuntimeException $exception) {
                report($exception);

                return $this->uncertain($run);
            }
        });
    }

    /**
     * Inspect the original worker operation without submitting another migration.
     *
     * @param  RuntimeUpgradeRun  $run  Durable operation.
     * @param  Closure  $authorize  Recheck the actor under locks.
     * @return RuntimeUpgradeRun Confirmed or still uncertain state.
     */
    public function reconcile(RuntimeUpgradeRun $run, Closure $authorize): RuntimeUpgradeRun
    {
        return Cache::lock('runtime-upgrade:'.$run->id, 240)->block(5, function () use ($run, $authorize): RuntimeUpgradeRun {
            [$run, $environment] = $this->locked($run, authorize: $authorize, allowEmergency: true);
            abort_unless(in_array($run->state, ['submitted', 'queued', 'running', 'unknown', 'failed', 'settled'], true), 409);
            try {
                $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($environment);
                $status = $worker->runtimeUpgradeStatus($run->worker_site_slug, $run->id, $run->version, $run->reference);

                return $this->acceptStatus($run, $environment, $worker, $status, $authorize);
            } catch (RuntimeException $exception) {
                report($exception);

                return $this->uncertain($run);
            }
        });
    }

    /**
     * Retry only the same durable worker request after an ambiguous response.
     *
     * @param  RuntimeUpgradeRun  $run  Unconfirmed operation.
     * @param  Closure  $authorize  Recheck the actor under locks.
     * @return RuntimeUpgradeRun The original operation's state.
     */
    public function retry(RuntimeUpgradeRun $run, Closure $authorize): RuntimeUpgradeRun
    {
        return Cache::lock('runtime-upgrade:'.$run->id, 240)->block(5, function () use ($run, $authorize): RuntimeUpgradeRun {
            [$run, $environment] = $this->locked($run, authorize: $authorize);
            abort_unless(in_array($run->state, ['submitted', 'unknown'], true), 409);
            try {
                $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($environment);
                $status = $run->recovery_id === null
                    ? $worker->startRuntimeUpgrade($run->worker_site_slug, $run->id, $run->version, $run->reference)
                    : $worker->recoverRuntimeUpgrade($run->worker_site_slug, $run->id, $run->recovery_id, $run->version, $run->reference);

                return $this->acceptStatus($run, $environment, $worker, $status, $authorize);
            } catch (RuntimeException $exception) {
                report($exception);

                return $this->uncertain($run);
            }
        });
    }

    /**
     * Restore the safety backup only after an operator explicitly approves recovery.
     *
     * @param  RuntimeUpgradeRun  $run  Failed fenced operation.
     * @param  Closure  $authorize  Recheck the approving actor under locks.
     * @return RuntimeUpgradeRun Recovery state, retaining uncertainty.
     */
    public function recover(RuntimeUpgradeRun $run, Closure $authorize): RuntimeUpgradeRun
    {
        return Cache::lock('runtime-upgrade:'.$run->id, 240)->block(5, function () use ($run, $authorize): RuntimeUpgradeRun {
            [$run, $environment] = $this->locked($run, function (RuntimeUpgradeRun $current): void {
                abort_unless($current->state === 'failed', 409);
                $current->update(['recovery_id' => (string) Str::uuid(),
                    'state' => 'submitted', 'phase' => 'submitting recovery', 'error' => null]);
            }, $authorize);
            try {
                $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($environment);
                $status = $worker->recoverRuntimeUpgrade($run->worker_site_slug, $run->id, $run->recovery_id, $run->version, $run->reference);

                return $this->acceptStatus($run, $environment, $worker, $status, $authorize);
            } catch (RuntimeException $exception) {
                report($exception);

                return $this->uncertain($run);
            }
        });
    }

    /**
     * Release an approval that was never submitted to a worker.
     *
     * @param  RuntimeUpgradeRun  $run  Unsubmitted operation.
     * @param  Closure  $authorize  Recheck the actor under locks.
     * @return RuntimeUpgradeRun The cancelled operation.
     */
    public function cancel(RuntimeUpgradeRun $run, Closure $authorize): RuntimeUpgradeRun
    {
        return Cache::lock('runtime-upgrade:'.$run->id, 240)->block(5, function () use ($run, $authorize): RuntimeUpgradeRun {
            [$current] = $this->locked($run, function (RuntimeUpgradeRun $current, Collection $members): void {
                abort_unless(in_array($current->state, ['reserved', 'cancelled'], true), 409);
                $current->update(['state' => 'cancelled', 'phase' => 'cancelled']);
                foreach ($members as $member) {
                    $member->update(['worker_action_pending' => null, 'status_revision' => $member->status_revision + 1]);
                }
            }, $authorize);

            return $current;
        });
    }

    /**
     * Lock and validate the complete recorded group before any transition.
     *
     * @param  RuntimeUpgradeRun  $run  Expected operation.
     * @param  Closure|null  $transition  Optional transition within the transaction.
     * @param  Closure|null  $authorize  Recheck the actor before site locks.
     * @param  bool  $allowEmergency  Permit read-only settlement during emergency inspection.
     * @return array{RuntimeUpgradeRun, SiteEnvironment} Locked run and selected environment snapshots.
     */
    private function locked(RuntimeUpgradeRun $run, ?Closure $transition = null, ?Closure $authorize = null, bool $allowEmergency = false): array
    {
        return DB::transaction(function () use ($run, $transition, $authorize, $allowEmergency): array {
            $authorize?->__invoke();
            $site = Site::lockForUpdate()->findOrFail($run->site_id);
            $current = RuntimeUpgradeRun::lockForUpdate()->findOrFail($run->id);
            $members = $site->environments()->orderBy('id')->lockForUpdate()->get();
            $environment = $members->firstWhere('id', $current->site_environment_id);
            abort_unless($current->site_id === $site->id && $current->organization_id === $site->organization_id && $environment !== null
                && $environment->worker_connection_id === $current->worker_connection_id
                && $environment->worker_site_slug === $current->worker_site_slug
                && $this->placement($members) === $current->placement
                && $members->every(fn ($member) => $member->worker_claim_confirmed && ! $member->worker_deletion_pending
                    && $member->worker_action_pending === 'runtime:'.$current->id), 409);
            abort_if(! $allowEmergency && $site->emergency_stop_requested_at !== null, 409);
            $transition?->__invoke($current, $members, $site);

            return [$current, $environment];
        });
    }

    /**
     * Describe all placement fields relevant to a migration reservation.
     *
     * @param  Collection<int, SiteEnvironment>  $members  Ordered group.
     * @return array<int, array<string, mixed>> Stable placement.
     */
    private function placement(Collection $members): array
    {
        return $members->map(fn (SiteEnvironment $member) => $member->only([
            'id', 'name', 'worker_connection_id', 'worker_site_slug', 'port', 'url',
        ]))->all();
    }

    /**
     * Apply the worker's numeric MariaDB series policy before reserving a migration.
     *
     * @param  mixed  $source  Current major and minor series.
     * @param  mixed  $target  Proposed major and minor series.
     * @return bool Whether both series are valid and the target is not older.
     */
    private function databaseSeriesAtLeast(mixed $source, mixed $target): bool
    {
        $parse = static function (mixed $series): ?array {
            if (! is_string($series) || ! preg_match('/\A([1-9][0-9]*)\.(0|[1-9][0-9]*)\z/', $series, $parts)) {
                return null;
            }
            foreach ([$parts[1], $parts[2]] as $part) {
                if (strlen($part) > 10 || (strlen($part) === 10 && strcmp($part, '4294967295') > 0)) {
                    return null;
                }
            }

            return [(int) $parts[1], (int) $parts[2]];
        };
        $from = $parse($source);
        $to = $parse($target);

        return $from !== null && $to !== null && ($to[0] > $from[0] || ($to[0] === $from[0] && $to[1] >= $from[1]));
    }

    /**
     * Confirm a worker observation matches the reserved environment and runtime.
     *
     * @param  RuntimeUpgradeRun  $run  Approved operation.
     * @param  SiteEnvironment  $environment  Reserved environment.
     * @param  array<string, mixed>  $observed  Validated worker observation.
     * @param  string  $reference  Required runtime digest.
     * @param  string  $version  Required runtime version.
     * @param  bool  $allowStopped  Allow a verified stopped site after inspection.
     * @return void
     */
    private function assertObservation(RuntimeUpgradeRun $run, SiteEnvironment $environment, array $observed, string $reference, string $version, bool $allowStopped = false): void
    {
        if (($observed['slug'] ?? null) !== $run->worker_site_slug
            || ! in_array($observed['status'] ?? null, $allowStopped ? ['ready', 'stopped'] : ['ready'], true)
            || ($observed['url'] ?? null) !== $environment->url || ($observed['port'] ?? null) !== $environment->port
            || ($observed['theme_slug'] ?? null) !== $environment->site->slug
            || ($observed['environment'] ?? null) !== $environment->name
            || ($observed['runtime_reference'] ?? null) !== $reference || ($observed['runtime_version'] ?? null) !== $version
            || ($observed['is_demo'] ?? false)) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.upgrade-observation-mismatch'));
        }
    }

    /**
     * Record a validated status and release only after a matching ready observation.
     *
     * @param  RuntimeUpgradeRun  $run  Approved operation.
     * @param  SiteEnvironment  $environment  Reserved environment.
     * @param  AerisWorker  $worker  Authenticated worker.
     * @param  array<string, mixed>  $status  Validated operation status.
     * @param  Closure  $authorize  Recheck the actor before applying the result.
     * @return RuntimeUpgradeRun Persisted state.
     */
    private function acceptStatus(RuntimeUpgradeRun $run, SiteEnvironment $environment, AerisWorker $worker, array $status, Closure $authorize): RuntimeUpgradeRun
    {
        if (($status['recovery_id'] ?? null) !== $run->recovery_id) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.upgrade-observation-mismatch'));
        }
        $observation = null;
        if ($status['state'] === 'succeeded') {
            $recovered = $status['outcome'] === 'recovered';
            if ($recovered !== ($run->recovery_id !== null)) {
                throw new RuntimeException(Copy::text('messages.workers.runtime.upgrade-observation-mismatch'));
            }
            if (! Site::whereKey($run->site_id)->whereNotNull('emergency_stop_requested_at')->exists()) {
                $observation = $worker->getSite($run->worker_site_slug);
                $this->assertObservation($run, $environment, $observation,
                    $recovered ? $run->previous_reference : $run->reference,
                    $recovered ? $run->previous_version : $run->version, true);
            }
        }
        [$current] = $this->locked($run, function (RuntimeUpgradeRun $current, Collection $members, Site $site) use ($status, $observation): void {
            $settled = $status['state'] === 'succeeded' && ($observation === null || $site->emergency_stop_requested_at !== null);
            $current->update(['state' => $settled ? 'settled' : $status['state'], 'phase' => $settled ? 'awaiting emergency inspection' : $status['phase'],
                'outcome' => $status['outcome'] ?? null,
                'error' => $status['state'] === 'failed' ? Copy::text('messages.workers.runtime.upgrade-failed') : null]);
            if ($observation !== null && ! $settled) {
                foreach ($members as $member) {
                    $changes = ['worker_action_pending' => null, 'status_revision' => $member->status_revision + 1];
                    if ($member->id === $current->site_environment_id) {
                        $changes += ['status' => $observation['status'], 'error' => null, 'status_checked_at' => now(), 'status_check_error' => null,
                            'runtime_version' => $observation['runtime_version']];
                    }
                    $member->update($changes);
                }
            }
        }, $authorize, allowEmergency: true);

        try {
            app(SiteBackups::class)->cleanupRuntimeWorkerCopy($current);
        } catch (RuntimeException $exception) {
            report($exception);
        }

        return $current;
    }

    /**
     * Keep an ambiguous worker response fenced for later inspection.
     *
     * @param  RuntimeUpgradeRun  $run  Operation whose outcome is unconfirmed.
     * @return RuntimeUpgradeRun The retained operation.
     */
    private function uncertain(RuntimeUpgradeRun $run): RuntimeUpgradeRun
    {
        [$current] = $this->locked($run, fn (RuntimeUpgradeRun $current) => $current->update([
            'state' => 'unknown', 'phase' => 'unconfirmed', 'error' => Copy::text('messages.workers.runtime.upgrade-unconfirmed'),
        ]), allowEmergency: true);

        return $current;
    }
}
