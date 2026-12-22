<?php

namespace MM\Aeris\Workers\Services;

use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\ServiceTypes\WordPressHosting;
use MM\Aeris\Features\Features;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\PlannedReservations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use Throwable;

class WorkerPools
{
    /**
     * Manage hosting infrastructure only while WordPress Hosting is offered to customers.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return isset(app(Features::class)->serviceTypes()[WordPressHosting::ID]);
    }

    /**
     * Enforce isolation while the caller holds the worker row lock.
     *
     * @param  WorkerConnection  $worker  Locked destination worker.
     * @param  string|null  $organizationId  Owning organization; local sites have none.
     * @param  string  $slug  Logical site's root slug, including before site creation.
     * @param  string|null  $holdId  Current order's authoritative resource hold.
     * @param  array<string, mixed>|null  $terms  Plan terms replacing the recorded ones, during a plan change.
     * @return void
     */
    public function assertPlacement(WorkerConnection $worker, ?string $organizationId, string $slug, ?string $holdId = null, ?array $terms = null): void
    {
        $site = Site::where('slug', $slug)->first();
        $request = $site === null ? null : PortalSiteRequest::where('site_id', $site->id)->first();
        $expected = ($terms ?? $request?->plan_snapshot)['worker_pool']['id'] ?? null;
        if ($expected !== null && $worker->worker_pool_id !== $expected) {
            throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.worker-pools.plan-pool')]);
        }
        if ($worker->worker_pool_id === null) {
            return;
        }
        $pool = $worker->workerPool()->firstOrFail();
        if ($pool->provider_size_id !== null
            && ($worker->connection_status !== 'online' || ! $worker->checked_at?->gte(now()->subMinutes(5))
                || ! $this->supportsEnvironmentLimit($pool, $worker->resource_status))) {
            throw ValidationException::withMessages(['worker_connection_id' => Copy::text('pages.provider-sizes.worker-limit-required')]);
        }
        $usage = app(WorkerUsage::class);
        $siteIds = $usage->siteIds($worker->id);
        $sites = Site::whereIn('id', $siteIds)->get(['id', 'slug', 'organization_id']);
        $holds = PortalPurchase::where('worker_connection_id', $worker->id)
            ->where(fn ($query) => $query->whereNotNull('reserved_slug')->orWhere('hold_release_pending', true))->get();
        $owned = $sites->contains('slug', $slug)
            || $holds->contains(fn (PortalPurchase $purchase): bool => $purchase->hold_id === $holdId
                || ($purchase->reserved_slug === $slug && $purchase->organization_id === $organizationId));
        if ((! $this->enabled() || ! $pool->enabled) && ! $owned) {
            throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.worker-pools.disabled')]);
        }
        if ($pool->mode === 'shared') {
            return;
        }
        if ($sites->count() !== count($siteIds)) {
            throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.worker-pools.unknown-ownership')]);
        }
        $conflict = $sites->contains(fn (Site $occupant): bool => $occupant->slug !== $slug)
            || $holds->contains(fn (PortalPurchase $purchase): bool => $purchase->hold_id !== $holdId
                && $purchase->siteRequest->slug !== $slug);
        if ($conflict) {
            throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.worker-pools.exclusive')]);
        }
    }

    /**
     * Read recent worker and routing observations without contacting servers on page render.
     *
     * @param  WorkerConnection  $worker  Pool member.
     * @return bool Whether observed capacity and routing can contribute to policy headroom.
     */
    public function ready(WorkerConnection $worker): bool
    {
        return $this->resourcesReady($worker)
            && app(CloudflareWorkerCompatibility::class)->status($worker)['operational'];
    }

    /**
     * Check capacity and runtime readiness before attempting routing setup.
     *
     * @param  WorkerConnection  $worker  Pool member.
     * @return bool Whether observed worker resources and runtime are ready.
     */
    public function resourcesReady(WorkerConnection $worker): bool
    {
        $status = $worker->resource_status;

        return $worker->connection_status === 'online' && $worker->checked_at?->gte(now()->subMinutes(5))
            && $worker->pool_runtime_ready === true && $worker->pool_runtime_checked_at?->gte(now()->subMinutes(5))
            && $worker->pending_tls_renewal === null
            && ! in_array($worker->update_state, ['accepted', 'running', 'uncertain'], true)
            && ($status['configured'] ?? false) === true
            && ($status['environment_reservations'] ?? false) === true
            && ($status['resource_holds_supported'] ?? false) === true
            && is_int($status['remaining']['cpu_millis'] ?? null) && $status['remaining']['cpu_millis'] >= 0
            && is_int($status['remaining']['memory_mb'] ?? null) && $status['remaining']['memory_mb'] >= 0
            && is_int($status['disk_remaining_mb'] ?? null) && $status['disk_remaining_mb'] >= 0
            && ($worker->worker_pool_id === null || ($worker->workerPool !== null
                && $this->supportsEnvironmentLimit($worker->workerPool, $status)));
    }

    /**
     * Confirm a sized pool member enforces the machine size's capacity rules.
     *
     * Capacity is limited by CPU and memory, so the worker must report no total
     * environment cap, no hosting-size policy and the size's environment-type caps.
     *
     * @param  WorkerPool  $pool  Destination policy.
     * @param  mixed  $status  Worker capacity observation.
     * @return bool
     */
    public function supportsEnvironmentLimit(WorkerPool $pool, mixed $status): bool
    {
        if ($pool->provider_size_id === null) {
            return true;
        }
        $size = $pool->providerSize;

        if (! ($size !== null && $size->usage === $pool->mode && is_array($status)
            && ($status['environment_limit_supported'] ?? null) === true
            && ($status['max_environments'] ?? null) === 0
            && is_int($status['environment_slots_used'] ?? null) && $status['environment_slots_used'] >= 0
            && is_int($status['environments_registered'] ?? null) && $status['environments_registered'] >= 0
            && $status['environment_slots_used'] >= $status['environments_registered']
            && ($status['hosting_size_policy'] ?? []) === [])) {
            return false;
        }
        foreach (['development', 'staging', 'production'] as $environment) {
            $limit = $size->{"max_{$environment}_environments"};
            if (($status['environment_type_limits_supported'] ?? false) !== true) {
                if ($limit > 0) {
                    return false;
                }

                continue;
            }
            $actual = $status['environment_type_limits'][$environment] ?? null;
            $used = $status['environment_type_slots_used'][$environment] ?? null;
            if (! is_int($actual) || $actual !== $limit || ! is_int($used) || $used < 0
                || ($limit > 0 && $used > $limit)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Read each ready pool worker's authoritative capacity, less planned reservations.
     *
     * Called before taking provisioning locks so slow worker requests never hold them.
     *
     * @param  WorkerPool  $pool  Operator-defined policy.
     * @return array<int, array<string, mixed>|null> Capacity by worker ID; null when it could not be verified.
     */
    public function liveStatuses(WorkerPool $pool): array
    {
        $statuses = [];
        foreach ($pool->workers()->get() as $worker) {
            if (! $this->ready($worker)) {
                continue;
            }
            try {
                $statuses[$worker->id] = ResourcePlans::status(AerisWorker::forConnection($worker));
            } catch (Throwable $exception) {
                report($exception);
                $statuses[$worker->id] = null;
            }
        }

        return $statuses;
    }

    /**
     * Report spare workers and aggregate shared-hosting headroom after planned reservations.
     *
     * @param  WorkerPool  $pool  Operator-defined policy.
     * @param  array<int, array<string, mixed>|null>|null  $live  Verified capacity from liveStatuses(); null uses the monitor's cached status.
     * @return array{workers: int, ready: int, spare: int, cpu_millis: int, memory_mb: int, disk_mb: int, below_target: bool, at_limit: bool}
     */
    public function report(WorkerPool $pool, ?array $live = null): array
    {
        $result = ['workers' => 0, 'ready' => 0, 'spare' => 0, 'cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0];
        foreach ($pool->workers()->get() as $worker) {
            $result['workers']++;
            $status = $live === null && $this->ready($worker)
                ? ResourcePlans::withReservations($worker->resource_status, app(PlannedReservations::class)->forWorker($worker->id))
                : ($live[$worker->id] ?? null);
            if ($status === null) {
                continue;
            }
            $result['ready']++;
            $idle = ! app(WorkerUsage::class)->hasSites($worker->id) && ! app(WorkerUsage::class)->hasPendingWork($worker);
            $result['spare'] += $idle ? 1 : 0;
            if ($pool->mode === 'shared' || $idle) {
                $result['cpu_millis'] += $status['remaining']['cpu_millis'];
                $result['memory_mb'] += $status['remaining']['memory_mb'];
                $result['disk_mb'] += ($status['disk_quota_supported'] ?? false) ? $status['disk_remaining_mb'] : 0;
            }
        }
        $below = $result['spare'] < $pool->minimum_spare_workers;
        if ($pool->mode === 'shared') {
            $below = $below || $result['cpu_millis'] < $pool->spare_cpu_millis
                || $result['memory_mb'] < $pool->spare_memory_mb || $result['disk_mb'] < $pool->spare_disk_mb;
        }

        return $result + ['below_target' => $below, 'at_limit' => $result['workers'] >= $pool->maximum_workers];
    }
}
