<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MM\Aeris\Support\Models;

class Organization extends Model
{
    protected $table = 'organizations';

    protected $fillable = ['name', 'slug', 'require_mfa', 'domain_limit', 'site_limit'];

    /**
     * Cast the organization's security policy.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['require_mfa' => 'boolean', 'domain_limit' => 'integer', 'site_limit' => 'integer'];
    }

    /**
     * Get the organization's members and their roles.
     *
     * @return BelongsToMany
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(Models::user(), 'organization_user', 'organization_id', 'user_id')
            ->using(OrganizationMembership::class)
            ->withPivot('role')
            ->withTimestamps();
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
     * Get invitations issued for this organization.
     *
     * @return HasMany
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganizationInvitation::class, 'organization_id');
    }

    /**
     * Get durable external onboarding request records.
     *
     * @return HasMany
     */
    public function onboardingRequests(): HasMany
    {
        return $this->hasMany(OnboardingRequest::class, 'organization_id');
    }
}
