<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\CustomerPortal\ServiceTypes\WebHosting;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\ServiceType;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Models\ProviderSize;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\WorkerPools;

class PortalPlan extends Model
{
    protected $fillable = ['service_type', 'name', 'enabled', 'archived_at', 'currency', 'monthly_price', 'yearly_price', 'environments', 'included_domains', 'applications', 'includes_analytics', 'provider_size_id', 'location_ids'];

    /**
     * Location IDs to sync after the next save.
     *
     * @var array<int, int>|null
     */
    private ?array $pendingLocationIds = null;

    /**
     * Sync offered locations once the plan row exists.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::saved(function (self $plan): void {
            if ($plan->pendingLocationIds !== null) {
                $plan->locations()->sync($plan->pendingLocationIds);
                $plan->pendingLocationIds = null;
                $plan->unsetRelation('locations');
            }
        });
    }

    /**
     * Queue the offered locations for syncing when the plan is saved.
     *
     * @param  array<int, int|string>  $ids  Location IDs.
     * @return void
     */
    public function setLocationIdsAttribute(array $ids): void
    {
        $this->pendingLocationIds = array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Get the machine size every site on this plan is placed on.
     *
     * @return BelongsTo
     */
    public function providerSize(): BelongsTo
    {
        return $this->belongsTo(ProviderSize::class);
    }

    /**
     * Get the locations customers can choose for this plan.
     *
     * @return BelongsToMany
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'portal_plan_locations')->orderBy('name');
    }

    /**
     * Find the pool that places this plan's sites in a location.
     *
     * @param  int|null  $locationId  Chosen location.
     * @return WorkerPool|null Null when the plan is not offered there or no pool serves it.
     */
    public function poolFor(?int $locationId): ?WorkerPool
    {
        if ($locationId === null || ! $this->locations->contains('id', $locationId)) {
            return null;
        }

        return WorkerPool::serving($this->provider_size_id, $locationId);
    }

    /**
     * Resolve a submitted location, defaulting to the only one when a plan is offered in a single location.
     *
     * @param  int|string|null  $locationId  Submitted location, if any.
     * @return int|null
     */
    public function resolveLocation(int|string|null $locationId): ?int
    {
        if (filled($locationId)) {
            return (int) $locationId;
        }

        return $this->locations->count() === 1 ? $this->locations->first()->id : null;
    }

    /**
     * List the registered applications customers may run on this plan.
     *
     * @return array<int, string>
     */
    public function allowedApplications(): array
    {
        return array_values(array_intersect(app(ApplicationRegistry::class)->ids(), $this->applications ?? []));
    }

    /**
     * List this plan's applications currently offered to customers.
     *
     * @return array<int, string>
     */
    public function orderableApplications(): array
    {
        return array_values(array_intersect($this->allowedApplications(), WebHosting::offeredApplications()));
    }

    /**
     * Resolve a submitted application, defaulting to the only choice when exactly one is available.
     *
     * @param  mixed  $application  Submitted application ID, if any.
     * @param  array<int, string>  $choices  Applications the actor may choose.
     * @return string
     *
     * @throws ValidationException When the application is not one of the choices.
     */
    public static function resolveApplication(mixed $application, array $choices): string
    {
        if (blank($application) && count($choices) === 1) {
            return $choices[0];
        }
        if (! is_string($application) || ! in_array($application, $choices, true)) {
            throw ValidationException::withMessages(['application' => Copy::text('messages.plans.application-unavailable')]);
        }

        return $application;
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
        return ['provider_size_id' => 'integer', 'enabled' => 'boolean', 'archived_at' => 'datetime', 'monthly_price' => 'integer',
            'yearly_price' => 'integer', 'environments' => 'array', 'included_domains' => 'array', 'applications' => 'array',
            'includes_analytics' => 'boolean', 'stripe_livemode' => 'boolean', 'stripe_synced_at' => 'datetime'];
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
     * Capture prices, selected sizes, location and pool independently of later edits.
     *
     * @param  int|string|null  $locationId  Location the customer chose; optional when the plan has one location.
     * @return array<string, mixed>
     */
    public function snapshot(int|string|null $locationId = null): array
    {
        if ($this->currency !== app(InstanceCurrency::class)->current()->currency) {
            throw ValidationException::withMessages(['plan' => Copy::text('pages.instance-currency.plan-unavailable')]);
        }
        $locationId = $this->resolveLocation($locationId);
        if ($locationId === null) {
            throw ValidationException::withMessages(['location' => Copy::text('messages.plans.location-required')]);
        }
        $pool = $this->poolFor($locationId);
        if ($pool === null || ! app(WorkerPools::class)->enabled() || ! $pool->enabled) {
            throw ValidationException::withMessages(['location' => Copy::text('messages.worker-pools.disabled')]);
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
        $provider = $pool->providerSize;
        $location = $pool->location;

        return ['worker_pool' => ['id' => $pool->id, 'name' => $pool->name, 'mode' => $pool->mode],
            'provider_size' => ['id' => $provider->id, 'provider' => $provider->provider,
                'name' => $provider->name, 'usage' => $provider->usage],
            'location' => ['id' => $location->id, 'name' => $location->name],
            'name' => $this->name, 'currency' => $this->currency, 'monthly_price' => $this->monthly_price,
            'yearly_price' => $this->yearly_price, 'environments' => $environments,
            'included_domains' => array_values(array_intersect($this->included_domains ?? [], array_keys($environments))),
            'applications' => $this->allowedApplications(), 'includes_analytics' => (bool) $this->includes_analytics];
    }

    /**
     * Verify the pool serves the plan's machine size and the plan fits its usable capacity.
     *
     * @param  WorkerPool|null  $pool  Selected pool, if any.
     * @return bool
     */
    public function providerPlacementMatches(?WorkerPool $pool): bool
    {
        $size = $pool?->providerSize;

        return $pool !== null && $size !== null && $pool->provider_size_id === $this->provider_size_id
            && $size->usage === $pool->mode && $this->fitsMachine();
    }

    /**
     * Check that every included environment fits together on one server of the plan's machine size.
     *
     * @return bool
     */
    public function fitsMachine(): bool
    {
        $environments = $this->environments;
        $size = $this->providerSize;
        if (! is_array($environments) || ! isset($environments['production']) || $size === null) {
            return false;
        }
        $usable = $size->usableCapacity();
        $cpu = $memory = 0;
        try {
            foreach ($environments as $environment => $id) {
                $selected = EnvironmentSizes::find($environment, $id);
                $cpu += (int) $selected['cpu_millis'];
                $memory += (int) $selected['memory_mb'];
            }
        } catch (ValidationException) {
            return false;
        }

        return $cpu <= $usable['cpu_millis'] && $memory <= $usable['memory_mb'];
    }

    /**
     * List offered locations that have no enabled pool for the plan's machine size.
     *
     * @return array<int, string> Location names.
     */
    public function unservedLocations(): array
    {
        return $this->locations->reject(fn (Location $location): bool => (bool) $this->poolFor($location->id)?->enabled)
            ->pluck('name')->values()->all();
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
     * Describe the plan for order forms, resolving each environment's current size and offered locations.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $environmentSizes  Current sizes keyed by environment.
     * @param  bool  $operator  Whether operators may choose applications not offered to customers.
     * @return array<string, mixed> Plan identity, prices, server, environment sizes, locations, applications and whether it can be ordered.
     */
    public function choice(array $environmentSizes, bool $operator = false): array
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
        $orderable = $this->currency === app(InstanceCurrency::class)->current()->currency
            && ! collect($environments)->contains(fn (array $environment): bool => $environment['size'] === null)
            && app(WorkerPools::class)->enabled();
        $locations = $this->locations->map(function (Location $location) use ($orderable): array {
            $pool = $this->poolFor($location->id);

            return ['id' => $location->id, 'name' => $location->name,
                'available' => $orderable && $pool !== null && $pool->enabled && $this->providerPlacementMatches($pool)];
        })->values()->all();
        $server = $this->providerSize;
        $registry = app(ApplicationRegistry::class);
        $applications = $operator ? $this->allowedApplications() : $this->orderableApplications();

        return ['id' => $this->id, 'name' => $this->name, 'currency' => $this->currency,
            'monthly' => $this->monthly_price, 'yearly' => $this->yearly_price, 'environments' => $environments,
            'server' => $server === null ? null : ['dedicated' => $server->usage === 'dedicated',
                'label' => Copy::text('pages.worker-pools.server-types.'.$server->usage),
                'cpu_cores' => $server->cpu_cores, 'memory_gb' => $server->memory_gb, 'storage_gb' => $server->storage_gb],
            'locations' => $locations,
            'applications' => array_map(fn (string $id): array => ['id' => $id, 'label' => $registry->find($id)->label(),
                'administrator' => $registry->requiresAdministrator($id)], $applications),
            'available' => $applications !== [] && collect($locations)->contains('available', true)];
    }
}
