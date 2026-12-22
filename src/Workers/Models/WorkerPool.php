<?php

namespace MM\Aeris\Workers\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\Support\Copy;

class WorkerPool extends Model
{
    public const MODES = ['shared', 'dedicated'];

    protected $fillable = ['name', 'mode', 'enabled', 'minimum_spare_workers', 'maximum_workers',
        'spare_cpu_millis', 'spare_memory_mb', 'spare_disk_mb', 'provider_size_id', 'location_id', 'automatic_profile_id', 'automatic_addresses'];

    /**
     * Preserve isolation promised by existing order snapshots.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::updating(function (self $pool): void {
            if ($pool->isDirty('mode')) {
                throw ValidationException::withMessages(['mode' => Copy::text('messages.worker-pools.mode-fixed')]);
            }
            if ($pool->isDirty('provider_size_id')) {
                throw ValidationException::withMessages(['provider_size_id' => Copy::text('pages.provider-sizes.pool-fixed')]);
            }
            if ($pool->isDirty('location_id')) {
                throw ValidationException::withMessages(['location_id' => Copy::text('messages.worker-pools.location-fixed')]);
            }
        });
    }

    /**
     * Cast policy thresholds and availability.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'provider_size_id' => 'integer', 'location_id' => 'integer', 'minimum_spare_workers' => 'integer', 'maximum_workers' => 'integer',
            'spare_cpu_millis' => 'integer', 'spare_memory_mb' => 'integer', 'spare_disk_mb' => 'integer',
            'automatic_profile_id' => 'integer', 'automatic_addresses' => 'array'];
    }

    /**
     * Get the machine size associated with every worker in the pool.
     *
     * @return BelongsTo
     */
    public function providerSize(): BelongsTo
    {
        return $this->belongsTo(ProviderSize::class);
    }

    /**
     * Get the location every worker in the pool runs in.
     *
     * @return BelongsTo
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the pool's explicitly assigned workers.
     *
     * @return HasMany
     */
    public function workers(): HasMany
    {
        return $this->hasMany(WorkerConnection::class);
    }

    /**
     * Find plans whose machine size is offered in this pool's location.
     *
     * @return Builder<PortalPlan>
     */
    public function plans(): Builder
    {
        return PortalPlan::query()->where('provider_size_id', $this->provider_size_id)
            ->whereHas('locations', fn (Builder $query) => $query->whereKey($this->location_id));
    }

    /**
     * Find the pool serving a machine size in a location.
     *
     * @param  int|null  $sizeId  Machine size.
     * @param  int|null  $locationId  Location.
     * @return self|null
     */
    public static function serving(?int $sizeId, ?int $locationId): ?self
    {
        return $sizeId === null || $locationId === null ? null
            : self::where('provider_size_id', $sizeId)->where('location_id', $locationId)->first();
    }

    /**
     * Query provisioning profiles that build this pool's machine size through a connector in its location.
     *
     * @param  int|null  $sizeId  Machine size; defaults to the pool's.
     * @param  int|null  $locationId  Location; defaults to the pool's.
     * @return \Illuminate\Database\Query\Builder
     */
    public function profiles(?int $sizeId = null, ?int $locationId = null): \Illuminate\Database\Query\Builder
    {
        return DB::table('provisioning_profiles')
            ->join('provisioning_connectors', 'provisioning_connectors.id', '=', 'provisioning_profiles.provisioning_connector_id')
            ->where('provisioning_profiles.provider_size_id', $sizeId ?? $this->provider_size_id)
            ->where('provisioning_connectors.location_id', $locationId ?? $this->location_id)
            ->select('provisioning_profiles.*')->orderBy('provisioning_profiles.name');
    }

    /**
     * Describe shared or dedicated isolation using interface copy.
     *
     * @return string
     */
    public function modeLabel(): string
    {
        return Copy::text('pages.worker-pools.modes.'.$this->mode);
    }
}
