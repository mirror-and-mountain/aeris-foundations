<?php

namespace MM\Aeris\Alerts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\Sites\Models\Site;

class AlertRecipientGroup extends Model
{
    protected $guarded = ['id'];

    /**
     * Decode recipient and event selections.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['recipients' => 'array', 'events' => 'array', 'organization_id' => 'integer'];
    }

    /**
     * Resolve the site administrator for a personal group.
     *
     * @return BelongsTo
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(PortalMembership::class, 'portal_membership_id');
    }

    /**
     * Resolve selected customer sites.
     *
     * @return BelongsToMany
     */
    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'alert_recipient_group_sites');
    }
}
