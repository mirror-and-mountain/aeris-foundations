<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use MM\Aeris\Support\Models;

class Site extends Model
{
    protected $fillable = ['slug', 'title'];

    /**
     * Cast the managed synchronization policy and reconciliation timestamp.
     *
     * @return array<string, string> The native attribute types.
     */
    protected function casts(): array
    {
        return ['sync_templates' => 'array', 'sync_applied_at' => 'datetime'];
    }

    /**
     * Get the organization that owns this site.
     *
     * @return BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Models::organization());
    }

    /**
     * Get the verified domain reserved for this site.
     *
     * @return BelongsTo
     */
    public function organizationDomain(): BelongsTo
    {
        return $this->belongsTo(OrganizationDomain::class);
    }

    /**
     * Get the site's environments.
     *
     * @return HasMany
     */
    public function environments(): HasMany
    {
        return $this->hasMany(SiteEnvironment::class);
    }

    /**
     * Get the development environment shown in the local portal.
     *
     * @return HasOne
     */
    public function developmentEnvironment(): HasOne
    {
        return $this->hasOne(SiteEnvironment::class)->where('name', 'development');
    }

    /**
     * Get the first environment that anchors this site's worker collection.
     *
     * @return HasOne The original environment, independent of its type.
     */
    public function rootEnvironment(): HasOne
    {
        return $this->hasOne(SiteEnvironment::class)->oldestOfMany();
    }
}
