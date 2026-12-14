<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use MM\Aeris\Sites\Models\Site;

class CustomerAlertSubscription extends Model
{
    protected $guarded = ['id'];

    /**
     * Decode the customer's selected events.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['events' => 'array'];
    }

    /**
     * Resolve the membership that owns this subscription.
     *
     * @return BelongsTo
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(PortalMembership::class, 'portal_membership_id');
    }

    /**
     * Resolve sites selected for this subscription.
     *
     * @return BelongsToMany
     */
    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'customer_alert_subscription_sites');
    }
}
