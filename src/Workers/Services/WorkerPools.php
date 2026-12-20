<?php

namespace MM\Aeris\Workers\Services;

use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Features\Features;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;

class WorkerPools
{
    /**
     * Keep policy management opt-in and subordinate to WordPress Hosting.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return app(Features::class)->enabled('aeris.wordpress-hosting')
            && PortalSetting::current()->worker_pools_enabled === true;
    }

    /**
     * Enforce isolation while the caller holds the worker row lock.
     *
     * @param  WorkerConnection  $worker  Locked destination worker.
     * @param  string|null  $organizationId  Owning organization; local sites have none.
     * @param  string  $slug  Logical site's root slug, including before site creation.
     * @param  string|null  $holdId  Current order's authoritative resource hold.
     * @return void
     */
    public function assertPlacement(WorkerConnection $worker, ?string $organizationId, string $slug, ?string $holdId = null): void
    {
        $site = Site::where('slug', $slug)->first();
        $request = $site === null ? null : PortalSiteRequest::where('site_id', $site->id)->first();
        $expected = $request?->plan_snapshot['worker_pool']['id'] ?? null;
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
        if ($organizationId === null) {
            throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.worker-pools.organization-required')]);
        }
        $conflict = $sites->contains(fn (Site $occupant): bool => $pool->mode === 'dedicated-site'
            ? $occupant->slug !== $slug : $occupant->organization_id !== $organizationId);
        $conflict = $conflict || $holds->contains(fn (PortalPurchase $purchase): bool => $purchase->hold_id !== $holdId
            && ($pool->mode === 'dedicated-site'
                ? $purchase->siteRequest->slug !== $slug : $purchase->organization_id !== $organizationId));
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
     * Confirm a sized pool member reports and enforces the exact configured environment limit.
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
            && is_int($status['max_environments'] ?? null) && $status['max_environments'] === $size->max_environments
            && is_int($status['environment_slots_used'] ?? null) && $status['environment_slots_used'] >= 0
            && is_int($status['environments_registered'] ?? null) && $status['environments_registered'] >= 0
            && $status['environment_slots_used'] >= $status['environments_registered']
            && $status['environment_slots_used'] <= $size->max_environments)) {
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

        try {
            $expected = $size->hostingSizePolicy();
        } catch (ValidationException) {
            return false;
        }
        $actual = $status['hosting_size_policy'] ?? [];
        if ($expected === []) {
            return $actual === [];
        }
        $used = $status['hosting_size_slots_used'] ?? null;
        if (($status['hosting_size_policy_supported'] ?? false) !== true || ! is_array($actual) || ! is_array($used)
            || array_diff_key($expected, $actual) || array_diff_key($actual, $expected)
            || array_diff_key($expected, $used) || array_diff_key($used, $expected)) {
            return false;
        }
        foreach ($expected as $environment => $sizes) {
            if (! is_array($actual[$environment]) || ! is_array($used[$environment])
                || array_diff_key($sizes, $actual[$environment]) || array_diff_key($actual[$environment], $sizes)
                || array_diff_key($sizes, $used[$environment]) || array_diff_key($used[$environment], $sizes)) {
                return false;
            }
            foreach ($sizes as $id => $rule) {
                $reported = $actual[$environment][$id];
                $count = $used[$environment][$id];
                if (! is_array($reported) || ($reported['max_environments'] ?? null) !== $rule['max_environments']
                    || ($reported['resources'] ?? null) != $rule['resources']
                    || ! is_int($count) || $count < 0
                    || ($rule['max_environments'] > 0 && $count > $rule['max_environments'])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Report spare workers and aggregate observed shared-hosting headroom.
     *
     * @param  WorkerPool  $pool  Operator-defined policy.
     * @return array{workers: int, ready: int, spare: int, cpu_millis: int, memory_mb: int, disk_mb: int, below_target: bool, at_limit: bool}
     */
    public function report(WorkerPool $pool): array
    {
        $result = ['workers' => 0, 'ready' => 0, 'spare' => 0, 'cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0];
        foreach ($pool->workers()->get() as $worker) {
            $result['workers']++;
            if (! $this->ready($worker)) {
                continue;
            }
            $result['ready']++;
            $idle = ! app(WorkerUsage::class)->hasSites($worker->id) && ! app(WorkerUsage::class)->hasPendingWork($worker);
            $result['spare'] += $idle ? 1 : 0;
            if ($pool->mode === 'shared' || $idle) {
                $result['cpu_millis'] += $worker->resource_status['remaining']['cpu_millis'];
                $result['memory_mb'] += $worker->resource_status['remaining']['memory_mb'];
                $result['disk_mb'] += ($worker->resource_status['disk_quota_supported'] ?? false)
                    ? $worker->resource_status['disk_remaining_mb'] : 0;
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
