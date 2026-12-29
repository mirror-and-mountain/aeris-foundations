<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Models;

class PortalMembership extends Model
{
    protected $fillable = ['organization_id', 'portal_user_id', 'role', 'analytics_access'];

    /**
     * Get the membership's organization.
     *
     * @return BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Models::organization());
    }

    /**
     * Get the customer.
     *
     * @return BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(PortalUser::class, 'portal_user_id');
    }

    /**
     * Get explicitly assigned sites.
     *
     * @return BelongsToMany
     */
    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'portal_membership_sites');
    }

    /**
     * Replace the assigned sites, touching the membership when they change so update observers see it.
     *
     * @param  array<int, string>  $siteIds  The complete site assignment.
     * @return void
     */
    public function syncSites(array $siteIds): void
    {
        $changes = $this->sites()->sync($siteIds);
        if ($changes['attached'] !== [] || $changes['detached'] !== []) {
            $this->touch();
        }
    }
}
