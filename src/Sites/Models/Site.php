<?php

namespace MM\Aeris\Sites\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Organizations\Models\OrganizationDomain;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Models;

class Site extends Model
{
    use HasUlids;

    protected $fillable = ['slug', 'title', 'resource_plan', 'backup_location'];

    /**
     * Cast site resource and lifecycle metadata.
     *
     * @return array<string, string> The native attribute types.
     */
    protected function casts(): array
    {
        return ['resource_plan' => 'array',
            'emergency_stop_requested_at' => 'datetime', 'emergency_stop_results' => 'array'];
    }

    /**
     * List environment types permitted by the saved reservation, or all types for a legacy site.
     *
     * @return array<int, string> Permitted environment types.
     */
    public function entitledEnvironments(): array
    {
        if ($this->resource_plan === null) {
            return ResourcePlans::ENVIRONMENTS;
        }

        return ResourcePlans::valid($this->resource_plan) ? array_keys($this->resource_plan) : [];
    }

    /**
     * Determine whether a type may be created under this site's reservation.
     *
     * @param  string  $name  Requested environment type.
     * @return bool Whether the type is entitled.
     */
    public function allowsEnvironment(string $name): bool
    {
        return in_array($name, $this->entitledEnvironments(), true);
    }

    /**
     * Find the immutable terms for a customer-requested site, if any.
     *
     * @return HasOne
     */
    public function customerRequest(): HasOne
    {
        return $this->hasOne(PortalSiteRequest::class, 'site_id');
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
     * Determine whether a confirmed, non-deleting environment is running or stopped.
     *
     * @return bool Whether the site has a provisioned environment.
     */
    public function hasProvisionedEnvironment(): bool
    {
        return $this->environments->contains(fn (SiteEnvironment $environment): bool => $environment->worker_claim_confirmed
            && ! $environment->worker_deletion_pending && in_array($environment->status, ['ready', 'stopped'], true));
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
