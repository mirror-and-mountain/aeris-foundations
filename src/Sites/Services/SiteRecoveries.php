<?php

namespace MM\Aeris\Sites\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Applications\Meros\Services\SiteThemeSeeds;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\RecoveryBackupReleaseGuard;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\CustomerPortal\Services\CustomerPlanChanges;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEditorAccess;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Jobs\RunSiteRecovery;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteAddressClaim;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\OperationFailure;
use MM\Aeris\Support\Problems\Problem;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use MM\Aeris\Workers\Services\WorkerPools;
use RuntimeException;
use Throwable;

class SiteRecoveries
{
    /**
     * Pause failed monitoring attempts without deleting data or releasing reservations.
     *
     * @param  SiteRecovery  $recovery  The authorized operation reporting a retryable failure.
     * @return void
     */
    public function pause(SiteRecovery $recovery): void
    {
        try {
            Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery): void {
                DB::transaction(function () use ($recovery): void {
                    $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                    abort_unless(in_array($current->state, ['queued', 'running'], true)
                        && ($current->error !== null || $current->kind === 'fresh'), 409);
                    $current->update(['state' => 'unknown', 'error' => Copy::text('pages.sites.show.recovery-status.retries-paused')]);
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.recovery.service.this-operation-is-still-being-processed-stop'), previous: $exception);
        }
    }

    /**
     * Release an inspected failure only after confirming stable original placements.
     *
     * @param  SiteRecovery  $recovery  Portal-authorized failed or uncertain operation.
     * @return void
     */
    public function release(SiteRecovery $recovery): void
    {
        if ($recovery->kind === 'fresh') {
            app(SiteThemeSeeds::class)->release($recovery);

            return;
        }
        if (Site::whereKey($recovery->site_id)->whereNotNull('emergency_stop_requested_at')->exists()) {
            throw ValidationException::withMessages(['emergency_stop' => 'Emergency stop inspection is required before releasing this operation.'])->status(409);
        }
        try {
            Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery): void {
                app(RecoveryBackupReleaseGuard::class)->whileInactive($recovery->fresh(), function () use ($recovery): void {
                    DB::transaction(function () use ($recovery): void {
                        $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
                        abort_if($site->emergency_stop_requested_at !== null, 409);
                        $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                        abort_unless(in_array($current->state, ['failed', 'unknown'], true), 409);
                        $this->assertDistributedRecoveryPlacement($site, $current);
                        $destination = AerisWorker::forConnection(WorkerConnection::findOrFail($current->destination_worker_id));
                        $destination->checkRecoverySupport();
                        foreach ($current->environments as $entry) {
                            $operation = $destination->inspectRestore($entry['slug'], $entry['restore_id']);
                            abort_if($operation && in_array($operation['state'], ['queued', 'running'], true), 409, Copy::text('messages.shared.guards.a-worker-restore-is-still-active'));
                        }
                        if ($current->kind === 'migration') {
                            if (($current->routing['local_cleanup_complete'] ?? false)
                                || (isset($current->routing['address_mode']) && $current->routing['complete'])
                                || CloudflareHostname::whereIn('site_environment_id', array_column($current->environments, 'environment_id'))
                                    ->where('state', '!=', 'recorded')->exists()
                                || CloudflareRoute::whereIn('site_environment_id', array_column($current->environments, 'environment_id'))
                                    ->whereNotIn('id', array_column($current->routing['routes'], 'id'))->exists()) {
                                throw new RuntimeException(Copy::text('pages.sites.show.recovery-status.cutover-release-blocked'));
                            }
                            app(CloudflareRouting::class)->assertSourceRoutes($current->routing['routes']);
                        }
                        foreach ($site->environments()->lockForUpdate()->get() as $environment) {
                            abort_unless($environment->worker_action_pending === 'recovery:'.$current->id, 409);
                            $entry = collect($current->environments)->firstWhere('environment_id', $environment->id);
                            $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($environment->worker_connection_id));
                            try {
                                $result = $worker->getSite($environment->worker_site_slug);
                            } catch (RuntimeException $exception) {
                                if ($exception->getCode() !== 404 || $environment->worker_claim_confirmed) {
                                    throw $exception;
                                }
                                $environment->deleteOrFail();

                                continue;
                            }
                            if (! in_array($result['status'], ['ready', 'stopped', 'failed'], true)
                                || ($environment->worker_claim_confirmed && ($environment->url !== $result['url'] || $environment->port !== $result['port']))
                                || (! $environment->worker_claim_confirmed && ($entry === null || $entry['create'] === null
                                    || ($result['theme_slug'] ?? null) !== $site->slug
                                    || ($result['environment'] ?? null) !== $environment->name
                                    || ($result['source_site_slug'] ?? null) !== ($entry['create']['source_site_slug'] ?? null)
                                    || ($result['resources'] ?? null) != ($entry['create']['resources'] ?? null)
                                    || (isset($entry['create']['size_id']) && ($result['size_id'] ?? null) !== $entry['create']['size_id'])
                                    || (isset($entry['create']['public_url']) && $result['url'] !== $entry['create']['public_url'])))) {
                                throw new RuntimeException(Copy::text('messages.sites.recovery.service.a-worker-placement-or-outcome-is-not'));
                            }
                            $environment->update(['worker_claim_confirmed' => true, 'worker_action_pending' => null,
                                'status' => $result['status'], 'url' => $result['url'], 'port' => $result['port'],
                                'pending_url' => null, 'error' => $result['error'], 'status_revision' => $environment->status_revision + 1]);
                            if ($current->kind === 'migration') {
                                $entry = collect($current->environments)->firstWhere('environment_id', $environment->id);
                                $planned = $entry['create']['public_url'] ?? null;
                                if ($planned !== null && $planned !== $entry['url']
                                    && ! collect($current->routing['routes'])->contains(fn ($route) => 'https://'.$route['hostname'] === $planned)) {
                                    SiteAddressClaim::where('site_environment_id', $environment->id)->where('hostname', parse_url($planned, PHP_URL_HOST))->delete();
                                }
                            }
                        }
                        if (isset($current->routing['capacity_hold']['id'])
                            && ($current->routing['capacity_hold']['state'] ?? null) !== 'released') {
                            $destination->releaseResourceHold($current->routing['capacity_hold']['id']);
                        }
                        $current->update(['state' => 'cancelled', 'phase' => 'cancelled', 'finished_at' => now(),
                            'error' => Copy::text('messages.sites.recovery.service.released-after-operator-inspection-no-restore-or')]);
                    });
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.recovery.service.this-operation-is-still-being-processed-stop'), previous: $exception);
        }
    }

    /**
     * Restore a saved backup only into an existing environment of its source site.
     *
     * @param  Site  $site  Authorized source site.
     * @param  SiteBackup  $backup  Authorized completed snapshot.
     * @param  string  $destination  Existing destination environment name.
     * @return SiteRecovery Durable overwrite with a mandatory safety snapshot.
     */
    public function restore(Site $site, SiteBackup $backup, string $destination): SiteRecovery
    {
        try {
            return Cache::lock('site-backup:'.$backup->id, 1100)->block(5, function () use ($site, $backup, $destination): SiteRecovery {
                $backup = $backup->fresh();
                abort_unless($backup && $backup->site_id === $site->id && $backup->organization_id === $site->organization_id, 404);
                abort_unless($backup->state === 'ready', 409, Copy::text('messages.shared.guards.choose-a-completed-backup'));
                $stream = app(SiteBackups::class)->openVerified($backup);
                fclose($stream);

                return $this->reserve($site, 'restore', $destination, backupId: $backup->id);
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.recovery.service.this-backup-is-already-in-use-please'), previous: $exception);
        }
    }

    /**
     * Clone a whole environment into an existing or unused slot on the same site.
     *
     * @param  Site  $site  Authorized source site.
     * @param  string  $source  Running source environment name.
     * @param  string  $destination  Different destination environment name.
     * @param  int|null  $workerId  Assigned worker for a new destination, or null for the original worker.
     * @param  string|null  $sizeId  Explicit catalog size for a new noncommercial destination.
     * @return SiteRecovery Durable clone with safety backup for existing destinations.
     */
    public function clone(Site $site, string $source, string $destination, ?int $workerId = null, ?string $sizeId = null): SiteRecovery
    {
        abort_if($source === $destination, 422, Copy::text('messages.shared.guards.choose-a-different-destination-environment'));
        if (! $site->allowsEnvironment($destination)) {
            throw ValidationException::withMessages(['destination' => Copy::text('messages.sites.environments.plan.not-included')]);
        }
        if ($site->customerRequest()->exists() && $workerId !== null
            && $workerId !== $site->rootEnvironment?->worker_connection_id) {
            throw ValidationException::withMessages(['worker' => 'Customer plan environments must remain on the same worker.']);
        }

        return $this->reserve($site, 'clone', $destination, source: $source, workerId: $workerId, cloneSizeId: $sizeId);
    }

    /**
     * Move the complete environment collection without deleting its original data.
     *
     * @param  Site  $site  Portal-authorized site.
     * @param  int  $workerId  Different destination worker.
     * @param  bool  $addressChanges  Explicit approval to follow a different addressing mode.
     * @param  string|null  $addressPlan  Fingerprint of the addresses shown to the operator.
     * @param  bool  $resourceChanges  Explicit approval of destination-specific reductions.
     * @param  string|null  $resourceFingerprint  Fresh source and destination snapshot.
     * @param  array<string, mixed>|null  $resourcePlan  Complete approved destination reservation.
     * @return SiteRecovery Durable coordinated migration.
     */
    public function migrate(Site $site, int $workerId, bool $addressChanges = false, ?string $addressPlan = null,
        bool $resourceChanges = false, ?string $resourceFingerprint = null, ?array $resourcePlan = null): SiteRecovery
    {
        return $this->reserve($site, 'migration', workerId: $workerId, addressChanges: $addressChanges, addressPlan: $addressPlan,
            resourceChanges: $resourceChanges, resourceFingerprint: $resourceFingerprint, resourcePlan: $resourcePlan);
    }

    /**
     * Move the complete site onto a new plan's server with the new plan's exact sizes.
     *
     * Confirming the plan change approves the resulting resource and address changes.
     *
     * @param  Site  $site  Plan-linked site.
     * @param  int  $workerId  Assigned destination worker in the new plan's pool.
     * @param  array<string, mixed>  $terms  New plan terms, including environment sizes.
     * @param  int  $planChangeId  Tracked plan change.
     * @return SiteRecovery Durable coordinated migration.
     */
    public function migrateForPlanChange(Site $site, int $workerId, array $terms, int $planChangeId): SiteRecovery
    {
        return $this->reserve($site, 'migration', workerId: $workerId, planChange: ['id' => $planChangeId, 'terms' => $terms]);
    }

    /**
     * Preview complete destination funding without changing source container limits.
     *
     * @param  Site  $site  Authorized source collection.
     * @param  int  $workerId  Assigned destination worker.
     * @param  array<string, mixed>|null  $approved  Submitted plan; never silently resize it.
     * @param  bool  $fit  Explicitly permit a reviewed proposal below recommendation floors.
     * @param  array<string, mixed>|null  $planTerms  New plan terms whose exact sizes replace the current ones.
     * @return array<string, mixed> Resource preview and optimistic approval fingerprints.
     */
    public function migrationResources(Site $site, int $workerId, ?array $approved = null, bool $fit = false, ?array $planTerms = null): array
    {
        $site->loadMissing('environments', 'rootEnvironment');
        abort_if($site->rootEnvironment?->worker_connection_id === $workerId, 422);
        abort_unless($site->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
        $source = ResourcePlans::forSite($site);
        $commercial = $site->customerRequest()->exists();
        $target = $planTerms === null ? null : array_map(fn (array $size): array => $size['allocation'], $planTerms['environments']);
        if ($target === null && $commercial && ($fit || ($approved !== null && $approved != $source))) {
            throw ValidationException::withMessages(['resources' => 'Customer plan resource terms cannot be changed during migration.']);
        }
        $states = [];
        foreach ($site->environments as $environment) {
            $observed = app(SiteEnvironmentOperations::class)->workerFor($environment)->getSite($environment->worker_site_slug);
            if (($observed['resources'] ?? null) != $environment->resource_allocation
                || $observed['status'] !== $environment->status) {
                throw new RuntimeException('The source worker resource settings have changed. Reconcile its environment allocations before moving it.');
            }
            $snapshot = $environment->size_snapshot;
            if (isset($observed['size_id']) && (! is_array($snapshot)
                || ($snapshot['id'] ?? null) !== $observed['size_id']
                || ($snapshot['allocation'] ?? null) != $observed['resources'])) {
                throw new RuntimeException('The source worker hosting size differs from the recorded size. Reconcile it before moving the environment.');
            }
            if (! in_array($observed['status'], ['ready', 'stopped'], true)) {
                throw ValidationException::withMessages(['resources' => 'Only running or confirmed stopped environments can be moved. Resolve unfinished operations first.']);
            }
            $states[$environment->name] = $observed['status'];
        }
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($workerId));
        $status = ResourcePlans::status($worker, $site->id);
        if ($commercial) {
            $status = ResourcePlans::withReservations($status, app(PlannedReservations::class)
                ->uncreated($site, $planTerms ?? $site->customerRequest()->first()?->plan_snapshot));
        }
        $holdSupported = $worker->supportsRestoreResourceHolds();
        $capacityStates = $holdSupported ? array_fill_keys(array_keys($states), 'ready') : $states;
        $charged = count(array_filter($capacityStates, fn ($state, $name): bool => $name === 'production' || $state !== 'stopped', ARRAY_FILTER_USE_BOTH));
        if ($charged < count($capacityStates)) {
            $charged++;
        }
        $placementStatus = ResourcePlans::placementCapacity($status, $charged);
        $context = ['status' => ResourcePlans::publicStatus($placementStatus), 'reservation_states' => $capacityStates,
            'hold_supported' => $holdSupported];
        $context['profiles'] = array_map(fn (array $profile): array => array_intersect_key($profile, $source), ResourcePlans::profiles());
        try {
            $plan = $target ?? $approved ?? ResourcePlans::suggest($source, $placementStatus, $fit,
                states: $capacityStates, restoreStopped: true);
            if ($target === null && $commercial && $plan != $source) {
                throw ValidationException::withMessages(['resources' => 'The destination cannot accommodate the recorded plan allocation.']);
            }
            if ($target !== null && array_diff_key($states, $target)) {
                throw ValidationException::withMessages(['resources' => Copy::text('messages.sites.environments.plan.installed-not-included')]);
            }
            if ($target === null && (array_diff_key($source, $plan) || array_diff_key($plan, $source))) {
                throw ValidationException::withMessages(['resources' => Copy::text('messages.sites.environments.plan.migration-entitlements')]);
            }
            ResourcePlans::assertEnvironmentSlots($status, array_keys($states));
            ResourcePlans::assertCapacity($placementStatus, $plan, states: $capacityStates, restoreStopped: true);
            $sizeIds = [];
            foreach ($site->environments as $environment) {
                $allocation = $target === null
                    ? $this->migrationAllocation($environment->resource_allocation, $plan[$environment->name]) : $target[$environment->name];
                $snapshot = $target === null ? $environment->size_snapshot : $planTerms['environments'][$environment->name];
                $id = is_array($snapshot) && ($snapshot['allocation'] ?? null) == $allocation
                    && is_string($snapshot['id'] ?? null) ? $snapshot['id'] : null;
                ResourcePlans::assertHostingSizeCapacity($status, $environment->name, $id, $allocation);
                $sizeIds[$environment->name] = ($status['hosting_size_policy_supported'] ?? false) === true ? $id : null;
            }
        } catch (ValidationException $exception) {
            throw new ValidationException($exception->validator, response()->json($context + ['errors' => $exception->errors()], 422)
                ->header('Cache-Control', 'no-store'));
        }
        foreach ($target === null ? array_keys($source) : [] as $name) {
            if ($plan[$name]['disk_mb'] !== $source[$name]['disk_mb']) {
                throw ValidationException::withMessages(['resources' => 'Moving a site preserves its disk quota allowances. Review disk changes separately.']);
            }
        }
        $sourceFingerprint = $this->resourceSourceFingerprint($site);

        return $context + ['resource_plan' => $plan, 'source_plan' => $source, 'resources_changed' => $plan != $source,
            'totals' => ResourcePlans::reservationTotal($plan, $capacityStates, true), 'source_fingerprint' => $sourceFingerprint,
            'placement_overhead' => isset($status['new_environment_overhead'])
                ? array_map(fn (int $value): int => $value * $charged, $status['new_environment_overhead']) : null,
            'hosting_size_ids' => $sizeIds,
            'resource_fingerprint' => hash('sha256', json_encode([$workerId, $sourceFingerprint, $plan, $status, $holdSupported], JSON_THROW_ON_ERROR))];
    }

    /**
     * Apply the reviewed destination ceiling to one existing allocation.
     *
     * @param  array<string, mixed>  $allocation  Current environment allocation.
     * @param  array<string, mixed>  $ceiling  Approved destination limits.
     * @return array<string, mixed>
     */
    private function migrationAllocation(array $allocation, array $ceiling): array
    {
        foreach ($allocation as $service => &$limits) {
            if ($service !== 'disk_mb') {
                foreach (['cpu_millis', 'memory_mb'] as $unit) {
                    $limits[$unit] = min($limits[$unit], $ceiling[$service][$unit]);
                }
            }
        }
        unset($limits);

        return $allocation;
    }

    /**
     * Fence source placement and allocations while reserving a migration.
     *
     * @param  Site  $site  Source snapshot with its environments loaded.
     * @return string Stable allocation and placement fingerprint.
     */
    private function resourceSourceFingerprint(Site $site): string
    {
        return hash('sha256', json_encode([$site->id, $site->resource_plan,
            $site->environments->sortBy('id')->map(fn ($environment) => $environment->only([
                'id', 'name', 'status', 'worker_connection_id', 'worker_site_slug', 'resource_allocation', 'size_snapshot',
            ]))->values()->all()], JSON_THROW_ON_ERROR));
    }

    /**
     * Preview destination addresses without creating tunnels or changing provider resources.
     *
     * @param  Site  $site  Authorized source collection.
     * @param  int  $workerId  Registered destination worker.
     * @param  array<int, array<string, mixed>>|null  $routes  Already locked source routes, when reserving.
     * @return array{mode: string, changes: bool, urls: array<int, string|null>, fingerprint: string} Planned public URLs; null means destination localhost.
     */
    public function migrationPlan(Site $site, int $workerId, ?array $routes = null): array
    {
        $public = app(CloudflareApi::class)->workerDomains($workerId);
        $environments = $site->environments->sortBy('id')->values();
        $routes ??= CloudflareRoute::whereIn('site_environment_id', $environments->modelKeys())->get()->toArray();
        $urls = [];
        $changes = false;
        foreach ($environments as $environment) {
            $owned = collect($routes)->where('site_environment_id', $environment->id);
            $vanity = $owned->firstWhere('kind', 'site');
            $url = null;
            if ($public) {
                $url = $vanity === null
                    ? app(CloudflareRouting::class)->siteUrl($site->slug, $environment->name, $workerId, $site->cloudflare_zone_id)
                    : ($owned->contains(fn ($route) => 'https://'.$route['hostname'] === $environment->url)
                        ? $environment->url : 'https://'.$vanity['hostname']);
            }
            $urls[$environment->id] = $url;
            $changes = $changes || ($url === null ? str_starts_with($environment->url ?? '', 'https://') : $url !== $environment->url);
        }

        $mode = $public ? 'cloudflare' : 'local';

        return ['mode' => $mode, 'changes' => $changes, 'urls' => $urls,
            'fingerprint' => hash('sha256', json_encode([$site->id, $workerId, $mode, $urls,
                $environments->map(fn ($environment) => $environment->only(['id', 'worker_connection_id', 'url']))->all()], JSON_THROW_ON_ERROR))];
    }

    /**
     * Fence the whole collection before any snapshot, upload or worker mutation.
     *
     * @param  Site  $site  Authorized site.
     * @param  string  $kind  Restore, clone or migration.
     * @param  string|null  $destination  Selected same-site slot.
     * @param  string|null  $backupId  Completed input backup.
     * @param  string|null  $source  Clone source slot.
     * @param  int|null  $workerId  Migration or new-clone destination worker.
     * @param  bool  $addressChanges  Explicit approval for the planned address conversion.
     * @param  string|null  $addressPlan  Fingerprint of the approved address preview.
     * @param  bool  $resourceChanges  Explicit destination resource approval.
     * @param  string|null  $resourceFingerprint  Approved resource snapshot.
     * @param  array<string, mixed>|null  $resourcePlan  Complete destination reservation.
     * @param  string|null  $cloneSizeId  Explicit catalog size for a new noncommercial clone.
     * @param  array{id: int, terms: array<string, mixed>}|null  $planChange  Confirmed plan change moving the site.
     * @return SiteRecovery Durable reservation.
     */
    private function reserve(Site $site, string $kind, ?string $destination = null, ?string $backupId = null, ?string $source = null, ?int $workerId = null, bool $addressChanges = false, ?string $addressPlan = null,
        bool $resourceChanges = false, ?string $resourceFingerprint = null, ?array $resourcePlan = null, ?string $cloneSizeId = null, ?array $planChange = null): SiteRecovery
    {
        $queue = config('queue.default');
        if (! in_array(config('queue.connections.'.$queue.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$queue.'.retry_after') <= 1050) {
            throw new RuntimeException(Copy::text('messages.sites.recovery.service.configure-a-database-or-redis-queue-with'));
        }
        $site->loadMissing('environments', 'rootEnvironment');
        $resources = null;
        $localRoot = null;
        $cloneSize = null;
        $cloneAllocation = null;
        $cloneSourceAllocation = null;
        $cloneWorkerSizeId = null;
        $placementWorkerId = $workerId ?? $site->rootEnvironment?->worker_connection_id;
        $existingTarget = $site->environments->firstWhere('name', $destination);
        if ($cloneSizeId !== null && ($kind !== 'clone' || $existingTarget !== null || $site->customerRequest()->exists())) {
            throw ValidationException::withMessages(['size' => 'A hosting size can only be selected for a new noncommercial environment.']);
        }
        if ($kind === 'clone' && $existingTarget !== null && $workerId !== null) {
            abort_unless($existingTarget->worker_connection_id === $workerId, 422);
        }
        if ($kind === 'migration' || ($kind === 'clone' && ! $site->environments->contains('name', $destination))) {
            abort_unless($placementWorkerId !== null, 409);
            abort_unless($site->organization->workerAssignments()->where('worker_connection_id', $placementWorkerId)->exists(), 404);
            if ($kind === 'migration') {
                $resources = $this->migrationResources($site, $placementWorkerId, $resourcePlan, planTerms: $planChange['terms'] ?? null);
                if ($planChange === null && (($resources['resources_changed'] && (! $resourceChanges || $resourceFingerprint === null))
                    || ($resourceFingerprint !== null && ! hash_equals($resources['resource_fingerprint'], $resourceFingerprint)))) {
                    throw ValidationException::withMessages(['resource_changes' => 'Review the current destination resource plan and explicitly approve any reductions before moving this site.']);
                }
            } else {
                $sourceEnvironment = $site->environments->firstWhere('name', $source);
                abort_unless($sourceEnvironment, 409);
                $remote = $placementWorkerId !== $site->rootEnvironment?->worker_connection_id;
                if ($remote) {
                    $group = $site->environments->where('worker_connection_id', $placementWorkerId)->sortBy('id');
                    abort_unless($group->count() <= 1, 409);
                    $localRoot = $group->first();
                }
                if ($site->customerRequest !== null) {
                    $cloneSize = $site->customerRequest->plan_snapshot['environments'][$destination] ?? null;
                    $allocation = $cloneSize['allocation'] ?? null;
                    if (! ResourceAllocations::valid($allocation, $destination)) {
                        throw ValidationException::withMessages(['resources' => 'The recorded plan allocation is invalid.']);
                    }
                } elseif ($cloneSizeId !== null) {
                    $cloneSize = collect(EnvironmentSizes::options()[$destination] ?? [])->firstWhere('id', $cloneSizeId);
                    if ($cloneSize === null) {
                        throw ValidationException::withMessages(['size' => Copy::text('pages.infrastructure.choose-current-size')]);
                    }
                    $allocation = $cloneSize['allocation'];
                    $cloneSize = ['id' => $cloneSize['id'], 'name' => $cloneSize['name'], 'allocation' => $allocation];
                } else {
                    $cloneSourceAllocation = $sourceEnvironment->resource_allocation;
                    $allocation = ResourceAllocations::forClone($sourceEnvironment->resource_allocation, $sourceEnvironment->name, $destination);
                }
                $cloneAllocation = $allocation;
                $destinationWorker = AerisWorker::forConnection(WorkerConnection::findOrFail($placementWorkerId));
                if ($localRoot !== null) {
                    app(SiteEnvironmentOperations::class)->assertWorkerGroupRoot($site, $localRoot, $destinationWorker);
                }
                $capacity = ResourcePlans::checkEnvironment($destinationWorker, $allocation, $destination,
                    sizeId: $cloneSize['id'] ?? null, siteId: $site->id);
                if (($capacity['hosting_size_policy_supported'] ?? false) === true) {
                    $cloneWorkerSizeId = $cloneSize['id'] ?? null;
                }
            }
        }
        try {
            return Cache::lock('site-automation:'.$site->id, 240)->block(5, function () use ($site, $kind, $destination, $backupId, $source, $workerId, $addressChanges, $addressPlan, $resources, $localRoot, $cloneSize, $cloneAllocation, $cloneSourceAllocation, $cloneWorkerSizeId, $existingTarget, $planChange): SiteRecovery {
                return DB::transaction(function () use ($site, $kind, $destination, $backupId, $source, $workerId, $addressChanges, $addressPlan, $resources, $localRoot, $cloneSize, $cloneAllocation, $cloneSourceAllocation, $cloneWorkerSizeId, $existingTarget, $planChange): SiteRecovery {
                    $current = Site::lockForUpdate()->findOrFail($site->id);
                    abort_unless($current->organization_id === $site->organization_id, 409);
                    if ($kind === 'clone' && ! $current->allowsEnvironment($destination)) {
                        throw ValidationException::withMessages(['destination' => Copy::text('messages.sites.environments.plan.not-included')]);
                    }
                    $operations = app(SiteEnvironmentOperations::class);
                    $operations->assertSyncIdle($current);
                    $environments = $current->environments()->orderBy('id')->lockForUpdate()->get();
                    abort_if($environments->isEmpty(), 409, Copy::text('messages.shared.guards.this-site-has-no-environments'));
                    $root = $current->rootEnvironment()->firstOrFail();
                    $target = $environments->firstWhere('name', $destination);
                    if ($kind === 'clone') {
                        abort_unless($target?->id === $existingTarget?->id, 409);
                    }
                    $distributedRecovery = $kind !== 'migration'
                        && ($environments->contains(fn ($environment) => $environment->worker_connection_id !== $root->worker_connection_id)
                            || ($target === null && $workerId !== null && $workerId !== $root->worker_connection_id));
                    foreach ($environments as $environment) {
                        $operations->assertIdle($environment);
                        if ($distributedRecovery) {
                            $this->recoveryWorkerFor($current, $root, $environment);
                        } else {
                            $operations->workerFor($environment);
                        }
                    }
                    if ($distributedRecovery && $target !== null) {
                        abort_unless($workerId === null || $workerId === $target->worker_connection_id, 422);
                        $workerId = $target->worker_connection_id;
                    }
                    $workerId ??= $root->worker_connection_id;
                    if ($distributedRecovery && $target === null) {
                        abort_unless($current->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists()
                            && ($workerId === $root->worker_connection_id
                                || ($environments->where('worker_connection_id', $workerId)->count() === ($localRoot === null ? 0 : 1)
                                    && ($localRoot === null || ($environments->contains('id', $localRoot->id)
                                        && $environments->firstWhere('id', $localRoot->id)->worker_site_slug === $localRoot->worker_site_slug
                                        && $environments->firstWhere('id', $localRoot->id)->status === 'ready')))), 409);
                    }
                    $placementWorker = WorkerConnection::lockForUpdate()->findOrFail($workerId);
                    app(WorkerPools::class)->assertPlacement($placementWorker, $current->organization_id, $current->slug, terms: $planChange['terms'] ?? null);
                    $routes = [];
                    $plan = null;
                    if ($kind === 'migration') {
                        abort_if($workerId === $root->worker_connection_id, 422, Copy::text('messages.shared.guards.choose-a-different-worker'));
                        abort_unless($current->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                        $targets = $environments->sortBy(fn ($environment) => $environment->id === $root->id ? -1 : $environment->id);
                        $routes = CloudflareRoute::with('deployment')->whereIn('site_environment_id', $targets->modelKeys())->lockForUpdate()->get();
                        if (CloudflareHostname::whereIn('site_environment_id', $targets->modelKeys())
                            ->where(fn ($query) => $query->where('state', '!=', 'recorded')->orWhereNull('remote_id'))->exists()) {
                            throw new RuntimeException(Copy::text('pages.sites.show.recovery-status.hostname-unsettled'));
                        }
                        foreach ($routes as $route) {
                            abort_unless(in_array($route->kind, ['site', 'custom'], true) && $route->state === 'configured'
                                && $route->deployment?->worker_connection_id === $root->worker_connection_id, 409,
                                Copy::text('messages.shared.guards.resolve-routing-changes-and-remove-ssh-routes'));
                        }
                        $routes = $routes->map(fn ($route) => $route->only(['id', 'site_environment_id', 'cloudflare_deployment_id',
                            'kind', 'hostname', 'origin', 'origin_request', 'dns_id']))->all();
                        $current->setRelation('environments', $environments);
                        if (! hash_equals($resources['source_fingerprint'], $this->resourceSourceFingerprint($current))) {
                            throw ValidationException::withMessages(['resources' => 'Source resource settings changed. Review the move preview again.']);
                        }
                        $plan = $this->migrationPlan($current, $workerId, $routes);
                        if ($planChange === null && $plan['changes'] && (! $addressChanges || $addressPlan === null || ! hash_equals($plan['fingerprint'], $addressPlan))) {
                            throw ValidationException::withMessages(['address_changes' => Copy::text('pages.sites.show.recovery-status.address-change-confirmation-required')]);
                        }
                    } else {
                        abort_unless(in_array($destination, ['development', 'staging', 'production'], true), 422);
                        $target = $environments->firstWhere('name', $destination);
                        if ($target === null) {
                            abort_unless($kind === 'clone' && $environments->count() < 3, 409, Copy::text('messages.shared.guards.choose-an-existing-destination'));
                            if ($cloneSourceAllocation !== null
                                && $environments->firstWhere('name', $source)?->resource_allocation != $cloneSourceAllocation) {
                                throw ValidationException::withMessages(['resources' => 'The source resource limits changed. Review the clone and try again.']);
                            }
                            $target = $current->environments()->create([
                                'name' => $destination, 'worker_connection_id' => $workerId,
                                'worker_site_slug' => substr($current->slug, 0, 25).'-'.match ($destination) {
                                    'development' => 'dev', 'staging' => 'stage', 'production' => 'prod'
                                }.'-'.Str::lower(Str::random(6)),
                                'status' => 'provisioning', 'worker_claim_confirmed' => false,
                                'resource_allocation' => $cloneAllocation,
                                'size_snapshot' => $cloneSize,
                            ]);
                            if ($distributedRecovery) {
                                $environments->push($target);
                            }
                        }
                        $targets = collect([$target]);
                    }
                    $cloneSource = $source === null ? null : $environments->firstWhere('name', $source);
                    abort_if($source !== null && (! $cloneSource || $cloneSource->status !== 'ready'), 409, Copy::text('messages.shared.guards.start-the-source-environment-first'));
                    $externalSource = null;
                    if ($distributedRecovery) {
                        $backupSource = $kind === 'restore' ? SiteBackup::findOrFail($backupId) : null;
                        $externalSource = $backupSource !== null
                            ? ['site_slug' => $backupSource->worker_site_slug, 'environment' => $backupSource->environment,
                                'worker_connection_id' => $backupSource->worker_connection_id]
                            : ['site_slug' => $cloneSource->worker_site_slug, 'environment' => $cloneSource->name,
                                'worker_connection_id' => $cloneSource->worker_connection_id];
                    }
                    if ($distributedRecovery) {
                        foreach (SiteEnvironmentOperations::accessCheckedEnvironments($environments) as $checked) {
                            $this->recoveryWorkerFor($current, $root, $checked)->assertThemeEditingClosed(
                                $checked->worker_site_slug, $current->hostedApplication(), $current->slug, $checked->name === 'development');
                        }
                    } else {
                        $operations->assertThemeEditingClosed($current);
                    }
                    $entries = [];
                    foreach ($targets as $target) {
                        $create = $kind === 'migration' || ! $target->worker_claim_confirmed;
                        abort_unless(($create && $kind === 'clone') || $target->status === 'ready'
                            || ($kind === 'migration' && $target->status === 'stopped'), 409, Copy::text('messages.shared.guards.start-the-destination-environments-first'));
                        $payload = null;
                        if ($create) {
                            abort_unless(ResourceAllocations::valid($target->resource_allocation, $target->name), 409);
                            $payload = ['application' => $current->application, 'theme_slug' => $current->slug, 'environment' => $target->name,
                                'title' => $target->title ?: $current->title, 'managed_ingress' => false,
                                'resources' => $target->resource_allocation];
                            if ($kind === 'clone' && $cloneWorkerSizeId !== null) {
                                $payload['size_id'] = $cloneWorkerSizeId;
                            }
                            if ($kind === 'migration') {
                                if ($target->status === 'stopped') {
                                    $payload['restore_stopped'] = true;
                                }
                                $payload['resources'] = $planChange === null
                                    ? $this->migrationAllocation($payload['resources'], $resources['resource_plan'][$target->name])
                                    : $resources['resource_plan'][$target->name];
                                if (isset($resources['hosting_size_ids'][$target->name])) {
                                    $payload['size_id'] = $resources['hosting_size_ids'][$target->name];
                                }
                            }
                            if ($kind === 'migration' && $plan['mode'] === 'cloudflare') {
                                $vanity = collect($routes)->first(fn ($route) => $route['site_environment_id'] === $target->id && $route['kind'] === 'site');
                                $payload['managed_ingress'] = true;
                                $payload['managed_ingress_hostname'] = $vanity['hostname'] ?? parse_url($plan['urls'][$target->id], PHP_URL_HOST);
                            }
                            if ($target->id !== $root->id
                                && ($kind === 'migration' || $target->worker_connection_id === $root->worker_connection_id)) {
                                $payload['source_site_slug'] = $root->worker_site_slug;
                            } elseif ($kind === 'clone' && $localRoot !== null) {
                                $payload['source_site_slug'] = $localRoot->worker_site_slug;
                            }
                            $url = $kind === 'migration' ? $plan['urls'][$target->id]
                                : app(CloudflareRouting::class)->siteUrl($current->slug, $target->name, $workerId, $current->cloudflare_zone_id);
                            if ($url !== null && str_starts_with($url, 'https://')) {
                                $payload['public_url'] = $url;
                                if ($kind === 'clone') {
                                    $payload['managed_ingress'] = true;
                                }
                                $operations->reserveAddress($target, $url);
                                $target->update(['pending_url' => $url]);
                            }
                        }
                        $entries[] = [
                            'environment_id' => $target->id, 'name' => $target->name, 'slug' => $target->worker_site_slug,
                            'worker_id' => $target->worker_connection_id, 'url' => $target->url, 'port' => $target->port,
                            'source_environment_id' => $kind === 'migration' ? $target->id : $cloneSource?->id,
                            'local_root_environment_id' => $localRoot?->id,
                            'restore_status' => $kind === 'migration' && $target->status === 'stopped' ? 'stopped' : 'ready',
                            'backup_id' => $backupId, 'safety_backup_id' => null, 'restore_id' => (string) Str::uuid(),
                            'create' => $payload, 'uploaded' => false, 'result' => null, 'cleaned' => false,
                            'external_source' => $externalSource,
                        ];
                    }
                    $routing = ['routes' => $routes, 'complete' => false, 'manual' => false,
                        'resource_plan' => $resources['resource_plan'] ?? null,
                        'address_mode' => $plan['mode'] ?? null];
                    if ($planChange !== null) {
                        $routing['plan_change'] = ['id' => $planChange['id'], 'sizes' => $planChange['terms']['environments']];
                    }
                    if ($kind === 'migration' && $resources['hold_supported']) {
                        $holdId = bin2hex(random_bytes(16));
                        $holdEnvironments = [];
                        foreach ($entries as &$entry) {
                            $entry['create']['resource_hold_id'] = $holdId;
                            $held = ['slug' => $entry['slug'], 'resources' => $entry['create']['resources']];
                            if (isset($entry['create']['size_id'])) {
                                $held['size_id'] = $entry['create']['size_id'];
                            }
                            $holdEnvironments[$entry['name']] = $held;
                        }
                        unset($entry);
                        $routing['capacity_hold'] = ['id' => $holdId, 'root_slug' => $entries[0]['slug'],
                            'environments' => $holdEnvironments, 'state' => 'planned'];
                    }
                    if ($distributedRecovery) {
                        $routing['recovery_organization_id'] = $current->organization_id;
                        $routing['recovery_placement'] = $environments->map(fn ($environment) => $environment->only(
                            ['id', 'name', 'worker_connection_id', 'worker_site_slug'],
                        ))->all();
                    }
                    $recovery = SiteRecovery::create(['site_id' => $current->id, 'kind' => $kind, 'destination_worker_id' => $workerId, 'operation_generation' => 0,
                        'environments' => $entries, 'routing' => $routing]);
                    $current->environments()->update(['worker_action_pending' => 'recovery:'.$recovery->id,
                        'status_revision' => DB::raw('status_revision + 1')]);
                    DB::afterCommit(function () use ($recovery): void {
                        try {
                            RunSiteRecovery::dispatch($recovery->id, $recovery->operation_generation);
                            OperationTelemetry::model($recovery, 'queued');
                        } catch (Throwable $exception) {
                            report($exception);
                            $recovery->update(['state' => 'unknown', 'error' => Copy::text('messages.sites.recovery.service.the-request-could-not-be-queued-contact')]);
                        }
                    });

                    return $recovery;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.recovery.service.another-site-operation-is-running-please-retry'), previous: $exception);
        }
    }

    /**
     * Resolve a confirmed existing recovery member without relaxing other site operations.
     *
     * @param  Site  $site  Locked logical site.
     * @param  SiteEnvironment  $root  Confirmed original environment.
     * @param  SiteEnvironment  $environment  Locked recovery member.
     * @param  bool  $allowUnconfirmed  Permit the approved new destination reservation.
     * @return AerisWorker Member's assigned worker.
     */
    private function recoveryWorkerFor(Site $site, SiteEnvironment $root, SiteEnvironment $environment, bool $allowUnconfirmed = false): AerisWorker
    {
        if (! $root->worker_claim_confirmed || (! $environment->worker_claim_confirmed && ! $allowUnconfirmed)
            || $environment->worker_connection_id === null || $environment->worker_site_slug === null) {
            throw new RuntimeException(Copy::text('messages.sites.environments.operations.the-environment-does-not-have-a-confirmed'));
        }
        if (! $site->organization->workerAssignments()->where('worker_connection_id', $environment->worker_connection_id)->exists()) {
            throw new RuntimeException(Copy::text('messages.sites.recovery.service.recovery-worker-unassigned'));
        }

        return AerisWorker::forConnection(WorkerConnection::findOrFail($environment->worker_connection_id));
    }

    /**
     * Recheck distributed recovery placements before advancing or committing work.
     *
     * @param  Site  $site  Current logical site.
     * @param  SiteRecovery  $recovery  Approved recovery journal.
     * @return void
     */
    private function assertDistributedRecoveryPlacement(Site $site, SiteRecovery $recovery): void
    {
        if (! array_key_exists('recovery_placement', $recovery->routing)
            && ! array_key_exists('recovery_organization_id', $recovery->routing)
            && ! collect($recovery->environments)->contains(fn ($entry) => ($entry['external_source'] ?? null) !== null)) {
            return;
        }
        $members = $site->environments()->orderBy('id')->get();
        if (! isset($recovery->routing['recovery_organization_id'], $recovery->routing['recovery_placement'])
            || $site->organization_id !== $recovery->routing['recovery_organization_id']
            || $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all()
                !== $recovery->routing['recovery_placement']) {
            throw OperationFailure::because(Problem::DestinationChanged, Copy::text('messages.sites.recovery.service.recovery-placement-changed'));
        }
        $root = $members->first();
        abort_unless($root !== null, 409);
        foreach ($members as $member) {
            abort_unless($member->worker_action_pending === 'recovery:'.$recovery->id && ! $member->worker_deletion_pending, 409);
            $entry = collect($recovery->environments)->firstWhere('environment_id', $member->id);
            $this->recoveryWorkerFor($site, $root, $member, $entry !== null && $entry['create'] !== null);
        }
        foreach ($recovery->environments as $entry) {
            $target = $members->firstWhere('id', $entry['environment_id']);
            abort_unless($target && $target->worker_connection_id === $entry['worker_id']
                && $target->worker_connection_id === $recovery->destination_worker_id
                && $target->worker_site_slug === $entry['slug'] && $target->name === $entry['name']
                && $target->url === $entry['url'] && $target->port === $entry['port'], 409);
            if ($recovery->kind === 'clone') {
                $source = $members->firstWhere('id', $entry['source_environment_id']);
                $identity = $entry['external_source'] ?? null;
                abort_unless($source && is_array($identity)
                    && $source->worker_connection_id === ($identity['worker_connection_id'] ?? null)
                    && $source->worker_site_slug === ($identity['site_slug'] ?? null)
                    && $source->name === ($identity['environment'] ?? null), 409);
            }
        }
    }

    /**
     * Renew a journaled migration hold or release it after every restore has settled.
     *
     * @param  SiteRecovery  $recovery  Active migration journal.
     * @param  array<int, array<string, mixed>>  $entries  Recorded destination environments.
     * @return bool Whether durable progress was recorded and reconciliation should restart.
     */
    private function maintainMigrationHold(SiteRecovery $recovery, array $entries): bool
    {
        $routing = $recovery->routing;
        $hold = $routing['capacity_hold'];
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($recovery->destination_worker_id));
        if (collect($entries)->every(fn ($entry): bool => $entry['result'] !== null)) {
            $worker->releaseResourceHold($hold['id']);
            $routing['capacity_hold']['state'] = 'released';
            unset($routing['capacity_hold']['renewal']);
            $this->advanceActive($recovery, ['routing' => $routing]);

            return true;
        }
        if (isset($hold['renewal'])) {
            $renewed = $worker->renewResourceHold($hold['confirmed'], $hold['renewal']);
            $routing['capacity_hold']['confirmed'] = $renewed;
            unset($routing['capacity_hold']['renewal']);
            $this->advanceActive($recovery, ['routing' => $routing]);

            return true;
        }
        $observed = $worker->resourceHold($hold['id']);
        if ($observed != $hold['confirmed']) {
            throw OperationFailure::because(Problem::CapacityUncertain, 'The destination capacity hold changed. Inspect the migration before retrying.');
        }
        if (CarbonImmutable::parse($observed['expires_at'])->lessThanOrEqualTo(now()->addMinutes(30))) {
            $routing['capacity_hold']['renewal'] = now()->utc()->addMinutes(50)->format('Y-m-d\TH:i:s\Z');
            $this->advanceActive($recovery, ['routing' => $routing]);

            return true;
        }

        return false;
    }

    /**
     * Advance a recovery without combining multiple long transfers in one queue attempt.
     *
     * @param  SiteRecovery  $recovery  Durable approved operation.
     * @return SiteRecovery Current progress.
     */
    public function reconcile(SiteRecovery $recovery): SiteRecovery
    {
        if ($recovery->kind === 'fresh') {
            return app(SiteThemeSeeds::class)->reconcile($recovery);
        }
        try {
            return Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery): SiteRecovery {
                $generation = $recovery->operation_generation;
                $recovery = $recovery->fresh();
                if ($recovery->operation_generation !== $generation || ! in_array($recovery->state, ['queued', 'running'], true)
                    || Site::whereKey($recovery->site_id)->whereNotNull('emergency_stop_requested_at')->exists()) {
                    return $recovery;
                }
                $site = Site::findOrFail($recovery->site_id);
                $entries = $recovery->environments;
                $this->assertDistributedRecoveryPlacement($site, $recovery);
                if ($recovery->kind === 'migration' && isset($recovery->routing['address_mode'])
                    && $recovery->routing['address_mode'] !== (app(CloudflareApi::class)->workerDomains($recovery->destination_worker_id) ? 'cloudflare' : 'local')) {
                    throw new RuntimeException(Copy::text('pages.workers.routing.errors.policy-changed'));
                }
                foreach ($site->environments as $environment) {
                    abort_unless($environment->worker_action_pending === 'recovery:'.$recovery->id && ! $environment->worker_deletion_pending, 409);
                }
                foreach ($entries as $entry) {
                    $environment = $site->environments->firstWhere('id', $entry['environment_id']);
                    abort_unless($environment && $environment->worker_connection_id === $entry['worker_id']
                        && $environment->worker_site_slug === $entry['slug'] && $environment->url === $entry['url'] && $environment->port === $entry['port'], 409);
                }
                if ($recovery->state === 'queued' || $recovery->phase === 'queued') {
                    $destinationWorker = AerisWorker::forConnection(WorkerConnection::findOrFail($recovery->destination_worker_id));
                    $destinationWorker->checkRecoverySupport(externalSource: collect($entries)->contains(fn ($entry) => ($entry['external_source'] ?? null) !== null));
                    if ($recovery->kind === 'migration') {
                        $hold = $recovery->routing['capacity_hold'] ?? null;
                        if ($hold !== null && ! $destinationWorker->supportsRestoreResourceHolds()) {
                            throw OperationFailure::because(Problem::CapacityUncertain, 'The destination no longer supports renewable restore capacity holds.');
                        }
                        AerisWorker::forConnection(WorkerConnection::findOrFail($entries[0]['worker_id']))->checkRecoverySupport(true);
                        $occupied = collect($destinationWorker->sites())->pluck('slug');
                        if ($occupied->intersect(array_column($entries, 'slug'))->isNotEmpty()) {
                            throw new RuntimeException(Copy::text('messages.sites.recovery.service.the-destination-already-contains-a-matching-site'));
                        }
                        if (($hold['state'] ?? null) === 'planned') {
                            $routing = $recovery->routing;
                            $routing['capacity_hold']['state'] = 'creating';
                            $routing['capacity_hold']['retry_before'] = now()->utc()->addMinutes(50)->format('Y-m-d\TH:i:s\Z');
                            $this->advanceActive($recovery, ['routing' => $routing]);

                            return $recovery->fresh();
                        }
                        if (($hold['state'] ?? null) === 'creating') {
                            if (now()->greaterThanOrEqualTo(CarbonImmutable::parse($hold['retry_before']))) {
                                throw OperationFailure::because(Problem::CapacityUncertain, 'The destination capacity hold creation outcome is uncertain. Inspect the migration before retrying.');
                            }
                            $confirmed = $destinationWorker->createResourceHold($hold['id'], $hold['root_slug'], $hold['environments']);
                            $routing = $recovery->routing;
                            $routing['capacity_hold']['state'] = 'active';
                            $routing['capacity_hold']['confirmed'] = $confirmed;
                            unset($routing['capacity_hold']['retry_before']);
                            $this->advanceActive($recovery, ['routing' => $routing]);

                            return $recovery->fresh();
                        }
                        if (($hold['state'] ?? null) === 'active' && $this->maintainMigrationHold($recovery, $entries)) {
                            return $recovery->fresh();
                        }
                    }
                    if ($recovery->kind === 'migration' && ($recovery->routing['address_mode'] ?? null) === 'local') {
                        app(CloudflareRouting::class)->assertSourceRoutes($recovery->routing['routes']);
                    } elseif ($recovery->routing['routes'] !== []) {
                        app(CloudflareRouting::class)->prepareSiteMoveRoutes($recovery->routing['routes'], $recovery->destination_worker_id);
                    } elseif (collect($entries)->contains(fn ($entry) => $entry['create']['managed_ingress'] ?? false)) {
                        app(CloudflareRouting::class)->ensureWorkerTunnel($recovery->destination_worker_id);
                    }
                    $this->advanceActive($recovery, ['state' => 'running', 'phase' => 'backing_up']);

                    return $recovery->fresh();
                }
                if ($recovery->kind === 'migration' && ($recovery->routing['capacity_hold']['state'] ?? null) === 'active') {
                    if ($this->maintainMigrationHold($recovery, $entries)) {
                        return $recovery->fresh();
                    }
                }
                $backups = app(SiteBackups::class);
                foreach ($entries as $index => &$entry) {
                    $sourceId = $entry['source_environment_id'];
                    foreach (['backup_id', 'safety_backup_id'] as $field) {
                        if ($field === 'backup_id' && $sourceId === null || $field === 'safety_backup_id'
                            && ($recovery->kind === 'migration' || $entry['create'] !== null)) {
                            continue;
                        }
                        $environmentId = $field === 'backup_id' ? $sourceId : $entry['environment_id'];
                        if ($entry[$field] === null) {
                            DB::transaction(function () use ($recovery, &$entries, $index, $field, $environmentId, $backups): void {
                                $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
                                abort_if($site->emergency_stop_requested_at !== null, 409);
                                $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                                abort_unless(in_array($current->state, ['queued', 'running'], true)
                                    && $current->operation_generation === $recovery->operation_generation, 409);
                                $environment = SiteEnvironment::lockForUpdate()->findOrFail($environmentId);
                                $backup = $backups->reserveForRecovery($environment, $current, $current->kind === 'migration');
                                $entries[$index][$field] = $backup->id;
                                $this->advanceActive($recovery, ['environments' => $entries, 'phase' => 'backing_up']);
                            });

                            return $recovery->fresh();
                        }
                        $backup = SiteBackup::findOrFail($entry[$field]);
                        if ($backup->state !== 'ready') {
                            if (in_array($backup->state, ['failed', 'unknown'], true)) {
                                $this->advanceActive($recovery, ['state' => 'failed', 'phase' => 'failed', 'error' => Copy::text('messages.sites.recovery.service.a-backup-could-not-be-completed-no')]);
                            } else {
                                $backups->reconcile($backup);
                            }

                            return $recovery->fresh();
                        }
                    }
                }
                unset($entry);
                $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($recovery->destination_worker_id));
                foreach ($entries as $index => &$entry) {
                    $backup = SiteBackup::findOrFail($entry['backup_id']);
                    $externalSource = $entry['external_source'] ?? null;
                    if ($externalSource !== null) {
                        abort_unless($backup->site_id === $site->id && $backup->organization_id === $site->organization_id
                            && $backup->worker_site_slug === $externalSource['site_slug']
                            && $backup->environment === $externalSource['environment']
                            && $backup->worker_connection_id === $externalSource['worker_connection_id'], 409);
                    }
                    if (! $entry['uploaded']) {
                        $stream = $backups->openVerified($backup);
                        try {
                            $worker->uploadRestore($entry['restore_id'], $stream, $backup->size, $backup->sha256);
                        } finally {
                            if (is_resource($stream)) {
                                fclose($stream);
                            }
                        }
                        $entry['uploaded'] = true;
                        $this->advanceActive($recovery, ['environments' => $entries, 'phase' => 'uploading']);

                        return $recovery->fresh();
                    }
                    if ($entry['result'] === null) {
                        if ($entry['local_root_environment_id'] ?? null) {
                            $localRoot = $site->environments->firstWhere('id', $entry['local_root_environment_id']);
                            abort_unless($localRoot && $localRoot->worker_connection_id === $recovery->destination_worker_id
                                && $localRoot->worker_site_slug === ($entry['create']['source_site_slug'] ?? null), 409);
                            app(SiteEnvironmentOperations::class)->assertWorkerGroupRoot($site, $localRoot, $worker);
                            $this->assertDistributedRecoveryPlacement($site, $recovery);
                        }
                        $sourceIdentity = $externalSource === null ? null : [
                            'site_slug' => $externalSource['site_slug'], 'environment' => $externalSource['environment'],
                        ];
                        $status = $worker->restoreStatus($entry['slug'], $entry['restore_id'], $backup->size, $backup->sha256, $entry['create'], $sourceIdentity);
                        $this->advanceActive($recovery, ['phase' => 'restoring']);
                        if ($status['state'] === 'failed') {
                            $this->advanceActive($recovery, ['state' => 'failed', 'phase' => 'failed',
                                'error' => Copy::text('messages.sites.recovery.service.restoration-failed-safety-backups-and-reservations-have')]);
                        } elseif ($status['state'] === 'succeeded') {
                            $result = $worker->getSite($entry['slug']);
                            if (isset($entry['create']['resources']) && ($result['resources'] ?? null) != $entry['create']['resources']) {
                                throw OperationFailure::because(Problem::DestinationChanged, 'The destination did not confirm the approved environment resource limits.');
                            }
                            if (isset($entry['create']['size_id']) && ($result['size_id'] ?? null) !== $entry['create']['size_id']) {
                                throw OperationFailure::because(Problem::DestinationChanged, 'The destination did not confirm the approved hosting size.');
                            }
                            if ($result['status'] !== ($entry['restore_status'] ?? 'ready') || ($entry['create'] === null && ($result['port'] !== $entry['port'] || $result['url'] !== $entry['url']))
                                || ($entry['create'] !== null && (($result['theme_slug'] ?? null) !== $site->slug
                                    || ($result['environment'] ?? null) !== $entry['name']
                                    || ($result['source_site_slug'] ?? null) !== ($entry['create']['source_site_slug'] ?? null)
                                    || (isset($entry['create']['public_url']) && $result['url'] !== $entry['create']['public_url'])))) {
                                throw OperationFailure::because(Problem::DestinationChanged, Copy::text('messages.sites.recovery.service.the-restored-environment-does-not-match-its'));
                            }
                            $entry['result'] = $result;
                            $this->advanceActive($recovery, ['environments' => $entries]);
                        }

                        return $recovery->fresh();
                    }
                    if (! $entry['cleaned']) {
                        $worker->deleteRestoreUpload($entry['restore_id']);
                        $entry['cleaned'] = true;
                        $this->advanceActive($recovery, ['environments' => $entries]);

                        return $recovery->fresh();
                    }
                }
                unset($entry);
                foreach ($entries as $entry) {
                    $current = $worker->getSite($entry['slug']);
                    if (isset($entry['create']['resources']) && ($current['resources'] ?? null) != $entry['create']['resources']) {
                        throw OperationFailure::because(Problem::DestinationChanged, 'Destination resource settings changed before completion. Inspect the worker before retrying.');
                    }
                    if (isset($entry['create']['size_id']) && ($current['size_id'] ?? null) !== $entry['create']['size_id']) {
                        throw OperationFailure::because(Problem::DestinationChanged, 'Destination hosting size changed before completion. Inspect the worker before retrying.');
                    }
                    if ($current['status'] !== ($entry['restore_status'] ?? 'ready') || $current['url'] !== $entry['result']['url'] || $current['port'] !== $entry['result']['port']) {
                        throw OperationFailure::because(Problem::DestinationChanged, Copy::text('messages.sites.recovery.service.a-restored-environment-changed-before-completion-inspect'));
                    }
                }
                if ($recovery->kind === 'migration') {
                    foreach ($entries as $entry) {
                        $original = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['worker_id']))->getSite($entry['slug']);
                        if ($original['status'] !== 'stopped' || $original['url'] !== $entry['url'] || $original['port'] !== $entry['port']) {
                            throw new RuntimeException(Copy::text('messages.sites.recovery.service.the-source-environment-is-no-longer-paused'));
                        }
                    }
                    if (! $recovery->routing['complete']) {
                        if (($recovery->routing['address_mode'] ?? null) === 'local') {
                            app(EnvironmentDeletionCleanup::class)->removeForMigration($recovery);
                            $current = $recovery->fresh();
                            if (! $current || $current->state !== 'running'
                                || $current->operation_generation !== $recovery->operation_generation) {
                                throw OperationFailure::because(Problem::Interrupted, 'This operation was stopped or released while it was being processed. Inspect its outcome before continuing.');
                            }
                            $recovery = $current;
                        } else {
                            app(CloudflareRouting::class)->moveSiteRoutes($recovery->routing['routes'], $recovery->destination_worker_id,
                                collect($entries)->mapWithKeys(fn ($entry) => [$entry['environment_id'] => $entry['result']['port']])->all());
                            foreach ($entries as $entry) {
                                if (($entry['create']['managed_ingress'] ?? false)
                                    && ! collect($recovery->routing['routes'])->contains(fn ($route) => $route['site_environment_id'] === $entry['environment_id'] && $route['kind'] === 'site')) {
                                    $environment = SiteEnvironment::findOrFail($entry['environment_id']);
                                    $environment->forceFill(['worker_connection_id' => $recovery->destination_worker_id,
                                        'worker_claim_confirmed' => true, 'status' => 'ready',
                                        'url' => $entry['result']['url'], 'port' => $entry['result']['port']]);
                                    app(CloudflareRouting::class)->publishSite($environment);
                                }
                            }
                        }
                        $routing = $recovery->routing;
                        $routing['complete'] = true;
                        $this->advanceActive($recovery, ['routing' => $routing, 'phase' => 'routing']);

                        return $recovery->fresh();
                    }
                    if ($recovery->routing['manual'] && ! $recovery->manual_routing_confirmed) {
                        $this->advanceActive($recovery, ['phase' => 'awaiting_routing']);

                        return $recovery->fresh();
                    }
                }
                if ($recovery->kind === 'clone' && ($entries[0]['create']['managed_ingress'] ?? false) && ! $recovery->routing['complete']) {
                    $environment = SiteEnvironment::findOrFail($entries[0]['environment_id']);
                    $environment->forceFill(['worker_claim_confirmed' => true, 'worker_action_pending' => null,
                        'url' => $entries[0]['result']['url'], 'port' => $entries[0]['result']['port'], 'status' => 'ready']);
                    app(CloudflareRouting::class)->publishSite($environment);
                    $routing = $recovery->routing;
                    $routing['complete'] = true;
                    $this->advanceActive($recovery, ['routing' => $routing, 'phase' => 'routing']);

                    return $recovery->fresh();
                }
                $this->finish($recovery);

                return $recovery->fresh();
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.recovery.service.this-operation-is-already-being-processed'), previous: $exception);
        }
    }

    private function advanceActive(SiteRecovery $recovery, array $attributes): void
    {
        DB::transaction(function () use ($recovery, $attributes): void {
            $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
            if ($site->emergency_stop_requested_at !== null) {
                throw OperationFailure::because(Problem::Interrupted, 'This operation was stopped or released while it was being processed. Inspect its outcome before continuing.');
            }
            $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
            if (! in_array($current->state, ['queued', 'running'], true)
                || $current->operation_generation !== $recovery->operation_generation
                || $current->kind !== $recovery->kind
                || $current->destination_worker_id !== $recovery->destination_worker_id
                || $current->environments !== $recovery->environments
                || $current->routing !== $recovery->routing) {
                throw OperationFailure::because(Problem::Interrupted, 'This operation was stopped or released while it was being processed. Inspect its outcome before continuing.');
            }
            $this->assertDistributedRecoveryPlacement($site, $current);
            $current->update($attributes);
            $recovery->setRawAttributes($current->getAttributes(), true);
        });
    }

    /**
     * Commit all destination placements together after confirmed restoration and routing.
     *
     * @param  SiteRecovery  $recovery  Completed worker operations.
     * @return void
     */
    private function finish(SiteRecovery $recovery): void
    {
        DB::transaction(function () use ($recovery): void {
            $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
            abort_if($site->emergency_stop_requested_at !== null, 409);
            $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
            abort_unless($current->state === 'running' && $current->operation_generation === $recovery->operation_generation
                && $current->kind === $recovery->kind && $current->destination_worker_id === $recovery->destination_worker_id
                && $current->environments === $recovery->environments && $current->routing === $recovery->routing, 409);
            $this->assertDistributedRecoveryPlacement($site, $current);
            WorkerConnection::lockForUpdate()->findOrFail($recovery->destination_worker_id);
            if ($recovery->kind === 'migration' && isset($current->routing['address_mode'])
                && $current->routing['address_mode'] !== (app(CloudflareApi::class)->workerDomains($recovery->destination_worker_id) ? 'cloudflare' : 'local')) {
                throw new RuntimeException(Copy::text('pages.workers.routing.errors.policy-changed'));
            }
            $planChange = $current->routing['plan_change'] ?? null;
            if ($planChange !== null) {
                app(CustomerPlanChanges::class)->applyMovedTerms((int) $planChange['id'], (string) $recovery->id);
            }
            foreach ($recovery->environments as $entry) {
                $environment = $site->environments()->lockForUpdate()->findOrFail($entry['environment_id']);
                abort_unless($environment->worker_action_pending === 'recovery:'.$recovery->id, 409);
                $environment->update(['worker_connection_id' => $recovery->destination_worker_id,
                    'worker_claim_confirmed' => true, 'status' => $entry['result']['status'], 'title' => $entry['result']['title'],
                    'url' => $entry['result']['url'], 'port' => $entry['result']['port'], 'pending_url' => null,
                    'error' => null, 'status_checked_at' => now(), 'status_check_error' => null]);
                if (isset($entry['create']['resources'])) {
                    $environment->update([
                        'size_snapshot' => $planChange !== null ? $planChange['sizes'][$environment->name]
                            : ($environment->resource_allocation == $entry['create']['resources'] ? $environment->size_snapshot : null),
                        'resource_allocation' => $entry['create']['resources'],
                    ]);
                }
            }
            if ($recovery->kind === 'migration') {
                if (isset($recovery->routing['resource_plan'])) {
                    $site->resource_plan = $recovery->routing['resource_plan'];
                }
                if (($recovery->routing['address_mode'] ?? null) === 'local') {
                    SiteAddressClaim::whereIn('site_environment_id', collect($recovery->environments)->pluck('environment_id'))->delete();
                    $site->organization_domain_id = null;
                }
            }
            $site->environments()->where('worker_action_pending', 'recovery:'.$recovery->id)
                ->update(['worker_action_pending' => null, 'status_revision' => DB::raw('status_revision + 1')]);
            $site->saveOrFail();
            $current->update(['state' => 'ready', 'phase' => 'complete', 'finished_at' => now(), 'error' => null]);
            DB::afterCommit(fn () => $this->provisionDevelopmentSSH($recovery));
            if ($planChange !== null) {
                DB::afterCommit(fn () => CustomerPlanChanges::advanceLater((int) $planChange['id']));
            }
        });
    }

    /**
     * Publish SSH aliases for development environments once their recovered placement is committed.
     *
     * Routing runs before the placement is saved, so the alias is deferred until now. Failures are reported
     * rather than reopening a completed operation; operators can enable SSH again from the environment.
     *
     * @param  SiteRecovery  $recovery  Completed recovery.
     * @return void
     */
    private function provisionDevelopmentSSH(SiteRecovery $recovery): void
    {
        foreach ($recovery->environments as $entry) {
            $environment = SiteEnvironment::find($entry['environment_id']);
            if ($environment?->name !== 'development' || $environment->worker_connection_id === null) {
                continue;
            }
            try {
                app(CloudflareEditorAccess::class)->provisionSSH($environment,
                    AerisWorker::forConnection(WorkerConnection::findOrFail($environment->worker_connection_id)));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
