<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\ServicePlanChange;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Organizations\Models\OrganizationWorkerAssignment;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\EnvironmentIssues;
use MM\Aeris\Sites\Services\PlannedReservations;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Exceptions\WorkerRejected;
use MM\Aeris\Workers\Jobs\ReplenishWorkerPool;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use MM\Aeris\Workers\Services\WorkerPools;
use RuntimeException;
use Throwable;

class CustomerPlanChanges
{
    /** Seconds before a failed billing update is retried. */
    private const BILLING_RETRY_SECONDS = 600;

    /**
     * List every plan and location the site could change to, with terms, method and any reason each is unavailable.
     *
     * @param  PortalSiteRequest  $request  Site order whose plan changes.
     * @return array<int, array{plan: PortalPlan, locations: array<int, array{location: Location, terms: array<string, mixed>|null, method: string|null, blocker: string|null}>}>
     */
    public function options(PortalSiteRequest $request): array
    {
        $currentLocation = $request->plan_snapshot['location']['id'] ?? null;
        $plans = PortalPlan::with('locations')->where('service_type', $request->plan?->service_type ?? $request->subscription?->service_type)
            ->where('enabled', true)->whereNull('archived_at')->orderBy('name')->get()
            ->filter(fn (PortalPlan $plan): bool => in_array($request->site?->application ?? $request->application, $plan->allowedApplications(), true));

        return $plans->map(fn (PortalPlan $plan): array => ['plan' => $plan, 'locations' => $plan->locations
            ->reject(fn (Location $location): bool => $plan->id === $request->portal_plan_id && $location->id === $currentLocation)
            ->map(fn (Location $location): array => ['location' => $location] + $this->preview($request, $plan, $location->id))
            ->values()->all()])
            ->filter(fn (array $option): bool => $option['locations'] !== [])->values()->all();
    }

    /**
     * Explain why the site cannot change plan at all, independent of the target plan.
     *
     * @param  PortalSiteRequest  $request  Site order.
     * @return string|null Reason, or null when a change may start.
     */
    public function blocker(PortalSiteRequest $request): ?string
    {
        $site = $request->site;
        $subscription = $request->subscription;
        if ($site === null || $subscription === null || ! is_array($request->plan_snapshot)) {
            return Copy::text('messages.plan-changes.no-site');
        }
        if ($subscription->cancellation_requested_at !== null) {
            return Copy::text('messages.plan-changes.cancelling');
        }
        if ($request->billing_stopped_at !== null) {
            return Copy::text('messages.plan-changes.billing-stopped');
        }
        if ($this->active($request) !== null) {
            return Copy::text('messages.plan-changes.in-progress');
        }
        if ($site->emergency_stop_requested_at !== null
            || SiteRecovery::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()
            || SiteSyncRun::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown'])->exists()) {
            return Copy::text('messages.plan-changes.site-busy');
        }
        foreach ($site->environments as $environment) {
            if ($environment->worker_action_pending !== null || $environment->worker_deletion_pending
                || ! in_array($environment->status, ['ready', 'stopped'], true)) {
                return Copy::text('messages.plan-changes.environment-busy', ['environment' => ucfirst($environment->name)]);
            }
        }

        return null;
    }

    /**
     * Describe changing one site to a plan: its terms, whether the site moves, and any blocker.
     *
     * @param  PortalSiteRequest  $request  Site order.
     * @param  PortalPlan  $plan  Target plan.
     * @param  int|null  $locationId  Target location; defaults to the site's current location.
     * @return array{terms: array<string, mixed>|null, method: string|null, blocker: string|null}
     */
    public function preview(PortalSiteRequest $request, PortalPlan $plan, ?int $locationId = null): array
    {
        $result = ['terms' => null, 'method' => null, 'blocker' => $this->blocker($request)];
        if ($result['blocker'] !== null) {
            return $result;
        }
        $current = $request->plan_snapshot;
        $locationId ??= $current['location']['id'] ?? null;
        if ($plan->id === $request->portal_plan_id && $locationId === ($current['location']['id'] ?? null)) {
            return ['blocker' => Copy::text('messages.plan-changes.current-plan')] + $result;
        }
        if (! $plan->enabled || $plan->archived_at !== null
            || $plan->service_type !== ($request->plan?->service_type ?? $request->subscription->service_type)) {
            return ['blocker' => Copy::text('messages.plan-changes.unavailable')] + $result;
        }
        $application = $request->site?->application ?? $request->application;
        if (! in_array($application, $plan->allowedApplications(), true)) {
            return ['blocker' => Copy::text('messages.plan-changes.application')] + $result;
        }
        try {
            $terms = $plan->snapshot($locationId);
        } catch (ValidationException) {
            return ['blocker' => Copy::text('messages.plan-changes.unavailable')] + $result;
        }
        $period = $current['period'] ?? 'monthly';
        $price = $terms[$period.'_price'] ?? null;
        if (! is_int($price) || $price < 1) {
            return ['blocker' => Copy::text('messages.plan-changes.period-unavailable')] + $result;
        }
        $terms['application'] = $application;
        $terms['period'] = $period;
        $terms['price'] = $price;
        $site = $request->site;
        $installed = $site->environments->pluck('name')->all();
        $missing = array_diff($installed, array_keys($terms['environments']));
        if ($missing !== []) {
            return ['terms' => $terms, 'blocker' => Copy::text('messages.plan-changes.environments-missing',
                ['environments' => implode(', ', array_map('ucfirst', $missing))])] + $result;
        }
        $domains = CloudflareHostname::whereIn('site_environment_id', $site->environments->modelKeys())->pluck('site_environment_id');
        foreach ($site->environments->whereIn('id', $domains) as $environment) {
            if (! in_array($environment->name, $terms['included_domains'] ?? [], true)) {
                return ['terms' => $terms, 'blocker' => Copy::text('messages.plan-changes.domain-missing',
                    ['environment' => ucfirst($environment->name)])] + $result;
            }
        }
        $method = $this->method($site, $current, $terms);
        if ($method === 'migration' && ! isset($terms['worker_pool']['id'])) {
            return ['terms' => $terms, 'blocker' => Copy::text('messages.plan-changes.pool-required')] + $result;
        }

        return ['terms' => $terms, 'method' => $method, 'blocker' => null];
    }

    /**
     * Get the change that currently holds the site, if any.
     *
     * @param  PortalSiteRequest  $request  Site order.
     * @return ServicePlanChange|null Active change.
     */
    public function active(PortalSiteRequest $request): ?ServicePlanChange
    {
        return ServicePlanChange::where('portal_site_request_id', $request->id)
            ->whereIn('state', ServicePlanChange::ACTIVE_STATES)->latest('id')->first();
    }

    /**
     * Get the most recent change for the site so its outcome can be shown.
     *
     * @param  PortalSiteRequest  $request  Site order.
     * @return ServicePlanChange|null Latest change.
     */
    public function latest(PortalSiteRequest $request): ?ServicePlanChange
    {
        return ServicePlanChange::with('fromPlan', 'toPlan')->where('portal_site_request_id', $request->id)->latest('id')->first();
    }

    /**
     * Start changing a site to another plan, resizing in place or moving it to a server in the new plan's pool.
     *
     * @param  PortalSiteRequest  $request  Site order.
     * @param  int  $planId  Target plan.
     * @param  int|null  $locationId  Target location; defaults to the site's current location.
     * @param  string  $by  Either operator or customer.
     * @param  string|null  $byId  Requesting user identifier.
     * @return ServicePlanChange Started change.
     */
    public function request(PortalSiteRequest $request, int $planId, ?int $locationId, string $by, ?string $byId): ServicePlanChange
    {
        $initial = $this->preview(PortalSiteRequest::with('site.environments', 'subscription', 'plan')->findOrFail($request->id),
            PortalPlan::findOrFail($planId), $locationId);
        if ($initial['blocker'] !== null) {
            throw ValidationException::withMessages(['plan' => $initial['blocker']]);
        }
        $method = $initial['method'];
        if ($method === 'resize' && ! $this->fitsInPlace(Site::with('environments', 'rootEnvironment')->findOrFail($request->site_id), $initial['terms'])) {
            if (($initial['terms']['worker_pool']['id'] ?? null) === null) {
                throw ValidationException::withMessages(['plan' => Copy::text('messages.plan-changes.unavailable')]);
            }
            $method = 'migration';
        }
        $change = DB::transaction(function () use ($request, $planId, $locationId, $by, $byId, $method): ServicePlanChange {
            $current = PortalSiteRequest::with('site.environments', 'subscription', 'plan')->lockForUpdate()->findOrFail($request->id);
            $plan = PortalPlan::lockForUpdate()->findOrFail($planId);
            $preview = $this->preview($current, $plan, $locationId);
            if ($preview['blocker'] !== null) {
                throw ValidationException::withMessages(['plan' => $preview['blocker']]);
            }

            return ServicePlanChange::create(['service_subscription_id' => $current->subscription->id,
                'portal_site_request_id' => $current->id, 'site_id' => $current->site_id,
                'from_plan_id' => $current->portal_plan_id, 'to_plan_id' => $plan->id,
                'previous_terms' => $current->plan_snapshot, 'terms' => $preview['terms'],
                'method' => $preview['method'] === 'migration' ? 'migration' : $method,
                'state' => 'queued', 'requested_by' => $by, 'requested_by_id' => $byId]);
        });
        if ($change->method === 'migration') {
            $this->startMigration($change);
        } else {
            self::advanceLater($change->id);
        }

        return $change->fresh();
    }

    /**
     * Advance every change that is waiting on work, billing retries or a moving site.
     *
     * @return void
     */
    public function runPending(): void
    {
        $ids = ServicePlanChange::whereIn('state', ServicePlanChange::ACTIVE_STATES)
            ->where(fn ($query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
            ->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            try {
                $this->advance($id);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * Continue a change outside the current request so the browser is not held while workers resize.
     *
     * @param  int  $id  Plan change.
     * @return void
     */
    public static function advanceLater(int $id): void
    {
        if (app()->runningInConsole()) {
            try {
                app(self::class)->advance($id);
            } catch (Throwable $exception) {
                report($exception);
            }

            return;
        }
        dispatch(fn () => app(self::class)->advance($id))->afterResponse();
    }

    /**
     * Move one change forward by a single exclusive step sequence.
     *
     * @param  int  $id  Plan change.
     * @return void
     */
    public function advance(int $id): void
    {
        Cache::lock('plan-change:'.$id, 900)->get(function () use ($id): void {
            $change = ServicePlanChange::find($id);
            if ($change === null || ! $change->active() || $change->retry_at?->isFuture()) {
                return;
            }
            if (in_array($change->state, ['queued', 'resizing'], true) && $change->method === 'resize') {
                $this->resize($change);
                $change->refresh();
            }
            if ($change->state === 'moving') {
                $recovery = SiteRecovery::find($change->site_recovery_id);
                if ($recovery === null || $recovery->state === 'cancelled') {
                    $this->fail($change, Copy::text('messages.plan-changes.move-cancelled'));

                    return;
                }
            }
            if ($change->state === 'billing') {
                $this->bill($change);
            }
        });
    }

    /**
     * Record the new terms while the confirmed move commits the site's new placement.
     *
     * Runs inside the recovery's finishing transaction, before environment placements are saved.
     *
     * @param  int  $id  Plan change.
     * @param  string  $recoveryId  Finishing recovery.
     * @return void
     */
    public function applyMovedTerms(int $id, string $recoveryId): void
    {
        $change = ServicePlanChange::lockForUpdate()->findOrFail($id);
        if ($change->state !== 'moving' || $change->site_recovery_id !== $recoveryId) {
            throw new RuntimeException('The plan change no longer matches this move.');
        }
        $this->applyTerms($change);
    }

    /**
     * Pick the cheapest safe way to reach the new terms.
     *
     * @param  Site  $site  Plan-linked site.
     * @param  array<string, mixed>  $current  Recorded terms.
     * @param  array<string, mixed>  $terms  New terms.
     * @return string Either resize or migration.
     */
    private function method(Site $site, array $current, array $terms): string
    {
        $pool = $terms['worker_pool']['id'] ?? null;
        $worker = WorkerConnection::find($site->rootEnvironment?->worker_connection_id);
        if ($worker === null || ($current['worker_pool']['id'] ?? null) !== $pool
            || ($current['provider_size']['id'] ?? null) !== ($terms['provider_size']['id'] ?? null)
            || ($pool !== null && $worker->worker_pool_id !== $pool)) {
            return 'migration';
        }
        foreach ($site->environments as $environment) {
            if ($environment->worker_connection_id !== $worker->id) {
                return 'migration';
            }
            $old = $environment->resource_allocation['disk_mb'] ?? null;
            $next = $terms['environments'][$environment->name]['allocation']['disk_mb'] ?? null;
            if ($old !== $next && ($old === 0 || $next === 0)) {
                return 'migration';
            }
        }

        return 'resize';
    }

    /**
     * Check that the current server can hold every environment the new plan includes.
     *
     * Installed environments are credited with their current sizes; included environments not yet
     * created need their full size, overhead and slots, as they did when the plan was bought.
     *
     * @param  Site  $site  Plan-linked site on one server.
     * @param  array<string, mixed>  $terms  New plan terms.
     * @return bool Whether resizing in place can deliver the new plan.
     */
    private function fitsInPlace(Site $site, array $terms): bool
    {
        $connection = WorkerConnection::find($site->rootEnvironment?->worker_connection_id);
        if ($connection === null) {
            return false;
        }
        if ($this->withinCurrentTerms($site, $terms)) {
            return true;
        }
        try {
            $status = ResourcePlans::status(AerisWorker::forConnection($connection), $site->id);
            $planned = app(PlannedReservations::class)->uncreated($site, $terms);
            $plan = [];
            $credit = [];
            foreach ($site->environments as $environment) {
                $size = $terms['environments'][$environment->name];
                $plan[] = $size['allocation'];
                $credit[] = $environment->resource_allocation;
                ResourcePlans::assertHostingSizeCapacity($status, $environment->name, $size['id'] ?? null,
                    $size['allocation'], $environment->size_snapshot['id'] ?? null);
            }
            foreach ($planned as $reservation) {
                $plan[] = $reservation['allocation'];
                ResourcePlans::assertHostingSizeCapacity($status, $reservation['name'], $reservation['size_id'], $reservation['allocation']);
            }
            ResourcePlans::assertEnvironmentSlots($status, array_column($planned, 'name'));
            ResourcePlans::assertCapacity(ResourcePlans::placementCapacity($status, count($planned)), $plan, ResourcePlans::total($credit));
        } catch (ValidationException|RuntimeException $exception) {
            return false;
        }

        return true;
    }

    /**
     * Check whether the new terms need no more space than the current plan already keeps on the server.
     *
     * @param  Site  $site  Plan-linked site.
     * @param  array<string, mixed>  $terms  New plan terms.
     * @return bool Whether every environment keeps its size and no unit grows.
     */
    private function withinCurrentTerms(Site $site, array $terms): bool
    {
        $current = PortalSiteRequest::where('site_id', $site->id)->first()?->plan_snapshot;
        if (! is_array($current['environments'] ?? null)) {
            return false;
        }
        $installed = $site->environments->keyBy('name');
        $before = [];
        $after = [];
        foreach ($terms['environments'] as $name => $size) {
            $old = $installed[$name]->resource_allocation ?? ($current['environments'][$name]['allocation'] ?? null);
            $oldId = isset($installed[$name]) ? ($installed[$name]->size_snapshot['id'] ?? null) : ($current['environments'][$name]['id'] ?? null);
            if (! is_array($old) || $oldId === null || $oldId !== ($size['id'] ?? null)) {
                return false;
            }
            $before[] = $old;
            $after[] = $size['allocation'];
        }
        $before = ResourcePlans::total($before);
        foreach (ResourcePlans::total($after) as $unit => $value) {
            if ($value > $before[$unit]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reserve a server in the new plan's pool and start moving the whole site onto it.
     *
     * @param  ServicePlanChange  $change  Queued migration change.
     * @return void
     */
    private function startMigration(ServicePlanChange $change): void
    {
        $site = Site::with('environments', 'rootEnvironment', 'organization')->findOrFail($change->site_id);
        $poolId = $change->terms['worker_pool']['id'];
        $candidates = WorkerConnection::where('worker_pool_id', $poolId)
            ->whereKeyNot($site->rootEnvironment->worker_connection_id)->orderBy('id')->get();
        $recoveries = app(SiteRecoveries::class);
        $pools = app(WorkerPools::class);
        foreach ($candidates as $candidate) {
            $created = false;
            try {
                DB::transaction(function () use ($candidate, $site, $change, $pools, &$created): void {
                    $worker = WorkerConnection::lockForUpdate()->findOrFail($candidate->id);
                    $pools->assertPlacement($worker, $site->organization_id, $site->slug, terms: $change->terms);
                    if (! $pools->resourcesReady($worker)) {
                        throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.worker-pools.not-ready')]);
                    }
                    $created = $site->organization->workerAssignments()
                        ->firstOrCreate(['worker_connection_id' => $worker->id])->wasRecentlyCreated;
                });
                $fresh = Site::with('environments', 'rootEnvironment', 'organization')->findOrFail($site->id);
                $recoveries->migrationResources($fresh, $candidate->id, planTerms: $change->terms);
                $recovery = $recoveries->migrateForPlanChange($fresh, $candidate->id, $change->terms, $change->id);
                $change->update(['state' => 'moving', 'destination_worker_id' => $candidate->id,
                    'site_recovery_id' => $recovery->id, 'error' => null]);
                ReplenishWorkerPool::afterClaim($poolId);

                return;
            } catch (Throwable $exception) {
                report($exception);
                if ($created) {
                    OrganizationWorkerAssignment::where('organization_id', $site->organization_id)
                        ->where('worker_connection_id', $candidate->id)->delete();
                }
            }
        }
        $change->delete();
        ReplenishWorkerPool::afterClaim($poolId);
        throw ValidationException::withMessages(['plan' => Copy::text('messages.plan-changes.no-server')]);
    }

    /**
     * Resize each environment on its current server, smallest first, then record the new terms.
     *
     * @param  ServicePlanChange  $change  Queued or resizing change.
     * @return void
     */
    private function resize(ServicePlanChange $change): void
    {
        $change->update(['state' => 'resizing']);
        $site = Site::with('environments')->findOrFail($change->site_id);
        $sizes = $change->terms['environments'];
        $pending = $site->environments->filter(fn (SiteEnvironment $environment): bool => $environment->resource_allocation != $sizes[$environment->name]['allocation']
                || ($environment->size_snapshot['id'] ?? null) !== $sizes[$environment->name]['id'])
            ->sortBy(fn (SiteEnvironment $environment): int => ResourcePlans::total([$sizes[$environment->name]['allocation']])['memory_mb']
                - ResourcePlans::total([$environment->resource_allocation])['memory_mb']);
        try {
            foreach ($pending as $environment) {
                $this->resizeEnvironment($change, $environment->fresh(), $sizes[$environment->name]);
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->restartStopped($change);
            $this->fail($change, $exception instanceof ValidationException
                ? collect($exception->errors())->flatten()->first() : $exception->getMessage());

            return;
        }
        DB::transaction(function () use ($change): void {
            $this->applyTerms(ServicePlanChange::lockForUpdate()->findOrFail($change->id));
            $site = Site::lockForUpdate()->findOrFail($change->site_id);
            $site->update(['resource_plan' => array_map(fn (array $size): array => $size['allocation'], $change->terms['environments'])]);
        });
    }

    /**
     * Stop, resize and restart one environment, leaving a visible issue when a worker result is uncertain.
     *
     * @param  ServicePlanChange  $change  Resizing change.
     * @param  SiteEnvironment  $environment  Environment on its current server.
     * @param  array{id: string, name: string, allocation: array<string, mixed>}  $size  Target size.
     * @return void
     */
    private function resizeEnvironment(ServicePlanChange $change, SiteEnvironment $environment, array $size): void
    {
        $operations = app(SiteEnvironmentOperations::class);
        $operations->assertSyncIdle($environment->site);
        $worker = $operations->workerForIndividual($environment);
        if ($environment->status === 'ready') {
            $progress = $change->progress ?? [];
            $progress['restart'][$environment->name] = true;
            $change->update(['progress' => $progress]);
            $environment = $this->operate($worker, $environment, 'stop');
        }
        $old = $environment->resource_allocation;
        $budget = ResourceAllocations::editCapacity($worker, $old, $environment->worker_site_slug, $environment->site_id);
        ResourceAllocations::checkEdit($worker, $old, $size['allocation'], $budget['credit'], $budget['capacity'], $budget['overhead']);
        if (isset($budget['capacity']['hosting_size_policy'])) {
            ResourcePlans::assertHostingSizeCapacity($budget['capacity'], $environment->name, $size['id'],
                $size['allocation'], $budget['size_id']);
        }
        $revision = $this->fence($environment, 'resources');
        try {
            $result = ($budget['capacity']['hosting_size_policy_supported'] ?? false) === true
                ? $worker->updateHostingSize($environment->worker_site_slug, $size['id'], $size['allocation'])
                : $worker->updateResources($environment->worker_site_slug, $size['allocation']);
            if ($result['port'] !== $environment->port || $result['url'] !== $environment->url || $result['status'] !== 'stopped') {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-returned-an-unexpected-environment-state'));
            }
        } catch (WorkerRejected $exception) {
            $this->reject($environment, $revision, 'resources', $exception->reason());
            throw $exception;
        } catch (RuntimeException $exception) {
            EnvironmentIssues::recordUnconfirmed($environment->id, 'resources', $revision);
            throw $exception;
        }
        $this->settle($environment, $revision, 'resources', ['resource_allocation' => $size['allocation'],
            'size_snapshot' => $size, 'status' => $result['status']]);
        if (($change->fresh()->progress['restart'][$environment->name] ?? false) === true) {
            $this->operate($worker, $environment->fresh(), 'start');
            $progress = $change->fresh()->progress;
            unset($progress['restart'][$environment->name]);
            $change->update(['progress' => $progress]);
        }
    }

    /**
     * Restart environments this change stopped before it failed, so a failed change does not leave sites offline.
     *
     * @param  ServicePlanChange  $change  Failing change.
     * @return void
     */
    private function restartStopped(ServicePlanChange $change): void
    {
        foreach (array_keys($change->fresh()->progress['restart'] ?? []) as $name) {
            $environment = SiteEnvironment::where('site_id', $change->site_id)->where('name', $name)->first();
            if ($environment === null || $environment->status !== 'stopped' || $environment->worker_action_pending !== null) {
                continue;
            }
            try {
                $this->operate(app(SiteEnvironmentOperations::class)->workerForIndividual($environment), $environment, 'start');
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * Run a fenced start or stop and record its confirmed state.
     *
     * @param  AerisWorker  $worker  Environment's worker.
     * @param  SiteEnvironment  $environment  Current environment.
     * @param  string  $action  Either start or stop.
     * @return SiteEnvironment Refreshed environment.
     */
    private function operate(AerisWorker $worker, SiteEnvironment $environment, string $action): SiteEnvironment
    {
        if ($action === 'start') {
            app(CustomerBillingGate::class)->assertCanStart($environment->site_id);
        }
        $revision = $this->fence($environment, $action);
        try {
            $result = $worker->operateSite($environment->worker_site_slug, $action);
            if ($result['port'] !== $environment->port || $result['url'] !== $environment->url
                || ! SiteEnvironmentOperations::lifecycleResultMatches($environment->status, $action, $result['status'])) {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-returned-an-unexpected-environment-state'));
            }
        } catch (WorkerRejected $exception) {
            $this->reject($environment, $revision, $action, $exception->reason());
            throw $exception;
        } catch (RuntimeException $exception) {
            EnvironmentIssues::recordUnconfirmed($environment->id, $action, $revision);
            throw $exception;
        }
        $this->settle($environment, $revision, $action, ['status' => $result['status'], 'error' => $result['error'] ?? null]);

        return $environment->fresh();
    }

    /**
     * Reserve an environment for one worker action.
     *
     * @param  SiteEnvironment  $environment  Snapshot taken before the action.
     * @param  string  $action  Plain worker action.
     * @return int Reserved revision.
     */
    private function fence(SiteEnvironment $environment, string $action): int
    {
        return DB::transaction(function () use ($environment, $action): int {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            app(SiteEnvironmentOperations::class)->assertSnapshot($current, $environment);
            $current->update(['worker_action_pending' => $action, 'status_revision' => $current->status_revision + 1]);

            return $current->status_revision;
        });
    }

    /**
     * Release a confirmed action and record its result.
     *
     * @param  SiteEnvironment  $environment  Snapshot taken before the action.
     * @param  int  $revision  Reserved revision.
     * @param  string  $action  Reserved action.
     * @param  array<string, mixed>  $attributes  Confirmed state.
     * @return void
     */
    private function settle(SiteEnvironment $environment, int $revision, string $action, array $attributes): void
    {
        DB::transaction(function () use ($environment, $revision, $action, $attributes): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            if ($current->status_revision !== $revision || $current->worker_action_pending !== $action
                || $current->worker_connection_id !== $environment->worker_connection_id) {
                throw new RuntimeException('The environment changed while its plan was changing.');
            }
            $current->update(['worker_action_pending' => null, 'status_revision' => $revision + 1,
                ...EnvironmentIssues::CLEARED, ...$attributes]);
        });
    }

    /**
     * Release an action the worker refused before changing anything, recording the reason.
     *
     * @param  SiteEnvironment  $environment  Snapshot taken before the action.
     * @param  int  $revision  Reserved revision.
     * @param  string  $action  Reserved action.
     * @param  string|null  $reason  Worker reason.
     * @return void
     */
    private function reject(SiteEnvironment $environment, int $revision, string $action, ?string $reason): void
    {
        SiteEnvironment::whereKey($environment->id)->where('status_revision', $revision)->where('worker_action_pending', $action)
            ->update(['worker_action_pending' => null, 'status_revision' => $revision + 1,
                'issue_action' => $action, 'issue_reason' => $reason, 'issue_definite' => true, 'issue_at' => now()]);
    }

    /**
     * Point the order and subscription at the new plan once the site matches it.
     *
     * @param  ServicePlanChange  $change  Locked change.
     * @return void
     */
    private function applyTerms(ServicePlanChange $change): void
    {
        $request = PortalSiteRequest::lockForUpdate()->findOrFail($change->portal_site_request_id);
        $request->update(['portal_plan_id' => $change->to_plan_id, 'plan_snapshot' => $change->terms]);
        ServiceSubscription::whereKey($change->service_subscription_id)->update(['portal_plan_id' => $change->to_plan_id]);
        $change->update(['state' => 'billing', 'applied_at' => now(), 'error' => null]);
    }

    /**
     * Move the Stripe subscription to the new price, invoicing the prorated difference immediately.
     *
     * @param  ServicePlanChange  $change  Change whose terms are applied.
     * @return void
     */
    private function bill(ServicePlanChange $change): void
    {
        $subscription = ServiceSubscription::findOrFail($change->service_subscription_id);
        $request = PortalSiteRequest::findOrFail($change->portal_site_request_id);
        $subscriptionId = $subscription->stripe_subscription_id
            ?? PortalPurchase::where('portal_site_request_id', $request->id)->value('stripe_subscription_id');
        if ($subscription->isComplimentary() || ! is_string($subscriptionId)) {
            $change->update(['state' => 'complete', 'completed_at' => now(), 'error' => null, 'retry_at' => null]);

            return;
        }
        try {
            if (! preg_match('/\Asub_[A-Za-z0-9]+\z/', $subscriptionId)) {
                throw new RuntimeException('No confirmed Stripe subscription is attached to this site.');
            }
            $stripe = app(Stripe::class);
            $customer = PortalBillingAccount::where('organization_id', $request->organization_id)->value('stripe_customer_id');
            $current = $stripe->request('GET', '/subscriptions/'.$subscriptionId);
            $this->assertSubscription($current, $subscriptionId, $customer);
            $item = $current['items']['data'][0] ?? null;
            if (! is_string($item['id'] ?? null) || count($current['items']['data']) !== 1) {
                throw new RuntimeException('The Stripe subscription does not have exactly one plan item.');
            }
            $line = app(StripePlanCatalog::class)->lineItem($request) ?? ['price_data' => [
                'currency' => strtolower($change->terms['currency']), 'unit_amount' => $change->terms['price'],
                'recurring' => ['interval' => $change->terms['period'] === 'yearly' ? 'year' : 'month'],
                'product' => is_array($item['price']['product'] ?? null) ? $item['price']['product']['id'] : $item['price']['product'],
            ]];
            $result = $stripe->request('POST', '/subscriptions/'.$subscriptionId, [
                'items' => [['id' => $item['id']] + $line],
                'proration_behavior' => 'always_invoice',
                'metadata' => ['aeris_plan_id' => (string) $change->to_plan_id],
            ], 'aeris-plan-change-'.$change->id);
            $this->assertSubscription($result, $subscriptionId, $customer);
            $subscription->update(['stripe_subscription_status' => $result['status'], 'stripe_synced_at' => now()]);
        } catch (Throwable $exception) {
            report($exception);
            $change->update(['retry_at' => now()->addSeconds(self::BILLING_RETRY_SECONDS),
                'error' => Copy::text('messages.plan-changes.billing-retry')]);

            return;
        }
        $change->update(['state' => 'complete', 'completed_at' => now(), 'error' => null, 'retry_at' => null]);
    }

    /**
     * Confirm a subscription response is the exact customer's Stripe object in the configured mode.
     *
     * @param  array<string, mixed>  $subscription  Stripe response.
     * @param  string  $subscriptionId  Expected subscription.
     * @param  string|null  $customerId  Expected customer.
     * @return void
     */
    private function assertSubscription(array $subscription, string $subscriptionId, ?string $customerId): void
    {
        $isLive = str_starts_with(app(Stripe::class)->credentials()['secret_key'], 'sk_live_');
        if ($customerId === null || ($subscription['id'] ?? null) !== $subscriptionId || ($subscription['customer'] ?? null) !== $customerId
            || ($subscription['livemode'] ?? null) !== $isLive || ! is_string($subscription['status'] ?? null)) {
            throw new RuntimeException('Stripe subscription ownership could not be confirmed.');
        }
    }

    /**
     * Stop a change, keeping the site on its previous plan and terms.
     *
     * @param  ServicePlanChange  $change  Failing change.
     * @param  string|null  $error  Reason shown to operators and customers.
     * @return void
     */
    private function fail(ServicePlanChange $change, ?string $error): void
    {
        $change->update(['state' => 'failed', 'error' => mb_substr($error ?: Copy::text('messages.plan-changes.failed'), 0, 1000),
            'completed_at' => now()]);
    }
}
