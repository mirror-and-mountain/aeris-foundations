<?php

namespace MM\Aeris\Organizations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Sites\Models\Site;

class Organization extends Model
{
    protected $table = 'organizations';

    protected $fillable = ['name', 'slug', 'domain_limit', 'site_limit'];

    /**
     * Cast the organization's security policy.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['domain_limit' => 'integer', 'site_limit' => 'integer', 'allow_customer_ssh' => 'boolean', 'allow_customer_vscode' => 'boolean'];
    }

    /**
     * Get the organization's sites.
     *
     * @return HasMany
     */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class, 'organization_id');
    }

    /**
     * Get the organization's domain claims.
     *
     * @return HasMany<OrganizationDomain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(OrganizationDomain::class, 'organization_id');
    }

    /**
     * Get worker assignments stored for this organization.
     *
     * @return HasMany<OrganizationWorkerAssignment, $this>
     */
    public function workerAssignments(): HasMany
    {
        return $this->hasMany(OrganizationWorkerAssignment::class, 'organization_id');
    }

    /**
     * Get customer site requests owned by this organization.
     *
     * @return HasMany
     */
    public function customerRequests(): HasMany
    {
        return $this->hasMany(PortalSiteRequest::class);
    }
}
