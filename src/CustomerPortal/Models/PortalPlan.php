<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\ServiceType;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\WorkerPools;

class PortalPlan extends Model
{
    protected $fillable = ['service_type', 'name', 'enabled', 'archived_at', 'currency', 'monthly_price', 'yearly_price', 'environments', 'included_domains', 'worker_pool_id', 'provider_size_id'];

    /**
     * Get the optional worker placement and isolation policy.
     *
     * @return BelongsTo
     */
    public function workerPool(): BelongsTo
    {
        return $this->belongsTo(WorkerPool::class);
    }

    /**
     * Get subscriptions that retain this plan, including cancelled subscriptions.
     *
     * @return HasMany
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(ServiceSubscription::class, 'portal_plan_id');
    }

    /**
     * Get orders that still reference this plan.
     *
     * @return HasMany
     */
    public function orders(): HasMany
    {
        return $this->hasMany(PortalSiteRequest::class, 'portal_plan_id');
    }

    /**
     * Get checkout offers that retain this plan.
     *
     * @return HasMany
     */
    public function offers(): HasMany
    {
        return $this->hasMany(ServiceOffer::class, 'portal_plan_id');
    }

    /**
     * Cast catalogue terms.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['worker_pool_id' => 'integer', 'provider_size_id' => 'integer', 'enabled' => 'boolean', 'archived_at' => 'datetime', 'monthly_price' => 'integer',
            'yearly_price' => 'integer', 'environments' => 'array', 'included_domains' => 'array',
            'stripe_livemode' => 'boolean', 'stripe_synced_at' => 'datetime'];
    }

    /**
     * Resolve the registered service type that defines this plan's specification.
     *
     * @return ServiceType
     */
    public function serviceType(): ServiceType
    {
        return app(Features::class)->serviceType($this->service_type)
            ?? throw new \RuntimeException('Unknown service type: '.$this->service_type);
    }

    /**
     * Capture prices, selected sizes and allocations independently of later edits.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        if ($this->currency !== app(InstanceCurrency::class)->current()->currency) {
            throw ValidationException::withMessages(['plan' => Copy::text('pages.instance-currency.plan-unavailable')]);
        }
        $pool = $this->worker_pool_id === null ? null : $this->workerPool()->firstOrFail();
        if ($pool !== null && (! app(WorkerPools::class)->enabled() || ! $pool->enabled)) {
            throw ValidationException::withMessages(['plan' => Copy::text('messages.worker-pools.disabled')]);
        }
        if (! $this->providerPlacementMatches($pool)) {
            throw ValidationException::withMessages(['plan' => Copy::text('pages.provider-sizes.plan-inactive')]);
        }
        $environments = [];
        foreach ($this->environments as $environment => $id) {
            $size = EnvironmentSizes::find($environment, $id);
            $environments[$environment] = ['id' => $size['id'], 'name' => $size['name'],
                'allocation' => EnvironmentSizes::allocation($size, $environment)];
        }

        $provider = $pool?->providerSize;

        return ($pool === null ? [] : ['worker_pool' => ['id' => $pool->id, 'name' => $pool->name, 'mode' => $pool->mode]])
            + ($provider === null ? [] : ['provider_size' => ['id' => $provider->id, 'provider' => $provider->provider,
                'name' => $provider->name, 'usage' => $provider->usage, 'max_environments' => $provider->max_environments]])
            + ['name' => $this->name, 'currency' => $this->currency, 'monthly_price' => $this->monthly_price,
                'yearly_price' => $this->yearly_price, 'environments' => $environments,
                'included_domains' => array_values(array_intersect($this->included_domains ?? [], array_keys($environments)))];
    }

    /**
     * Verify the plan and pool reference the same provider size and fit its environment limit.
     *
     * @param  WorkerPool|null  $pool  Selected pool, if any.
     * @return bool
     */
    public function providerPlacementMatches(?WorkerPool $pool): bool
    {
        if ($this->provider_size_id === null) {
            return $pool?->provider_size_id === null;
        }
        $size = $pool?->providerSize;

        return $pool !== null && $size !== null && $pool->provider_size_id === $this->provider_size_id
            && $size->usage === $pool->mode && count($this->environments ?? []) <= $size->max_environments;
    }

    /**
     * Bind displayed checkout terms to this plan for an explicit retry review.
     *
     * @param  array<string, mixed>  $snapshot  Current plan terms.
     * @return string
     */
    public function checkoutTermsToken(array $snapshot): string
    {
        return hash_hmac('sha256', json_encode([$this->id, $snapshot], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /**
     * Describe the plan for order forms, resolving each environment's current size.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $environmentSizes  Current sizes keyed by environment.
     * @return array<string, mixed> Plan identity, prices, environment sizes and whether every size still exists.
     */
    public function choice(array $environmentSizes): array
    {
        $environments = [];
        foreach ($this->environments as $environment => $id) {
            $size = collect($environmentSizes[$environment] ?? [])->firstWhere('id', $id);
            $environments[] = [
                'name' => ucfirst($environment), 'size' => $size['name'] ?? null,
                'cpu_millis' => $size['cpu_millis'] ?? null, 'memory_mb' => $size['memory_mb'] ?? null,
                'disk_mb' => $size['disk_mb'] ?? null,
                'domain_included' => in_array($environment, $this->included_domains ?? [], true),
            ];
        }

        return ['id' => $this->id, 'name' => $this->name, 'currency' => $this->currency,
            'monthly' => $this->monthly_price, 'yearly' => $this->yearly_price, 'environments' => $environments,
            'available' => $this->providerPlacementMatches($this->workerPool) && $this->currency === app(InstanceCurrency::class)->current()->currency
                && ! collect($environments)->contains(fn (array $environment): bool => $environment['size'] === null)
                && ($this->worker_pool_id === null || (app(WorkerPools::class)->enabled() && $this->workerPool?->enabled === true))];
    }
}
