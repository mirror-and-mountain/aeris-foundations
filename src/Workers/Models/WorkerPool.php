<?php

namespace MM\Aeris\Workers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\Support\Copy;

class WorkerPool extends Model
{
    public const MODES = ['shared', 'dedicated-site', 'dedicated-organization'];

    protected $fillable = ['name', 'mode', 'enabled', 'minimum_spare_workers', 'maximum_workers',
        'spare_cpu_millis', 'spare_memory_mb', 'spare_disk_mb', 'provider_size_id'];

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
        });
    }

    /**
     * Cast policy thresholds and availability.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'provider_size_id' => 'integer', 'minimum_spare_workers' => 'integer', 'maximum_workers' => 'integer',
            'spare_cpu_millis' => 'integer', 'spare_memory_mb' => 'integer', 'spare_disk_mb' => 'integer'];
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
     * Get the pool's explicitly assigned workers.
     *
     * @return HasMany
     */
    public function workers(): HasMany
    {
        return $this->hasMany(WorkerConnection::class);
    }

    /**
     * Get plans that place new sites into this pool.
     *
     * @return HasMany
     */
    public function plans(): HasMany
    {
        return $this->hasMany(PortalPlan::class);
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
