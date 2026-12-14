<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Support\Models;

class PortalPurchase extends Model
{
    protected $guarded = [];

    protected $hidden = ['admin_password', 'checkout_url'];

    /**
     * Encrypt temporary provisioning credentials and decode hold data.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['admin_password' => 'encrypted', 'checkout_url' => 'encrypted', 'hold_environments' => 'array',
            'checkout_expires_at' => 'datetime', 'stripe_session_expires_at' => 'datetime', 'hold_expires_at' => 'datetime',
            'lease_expires_at' => 'datetime', 'hold_release_pending' => 'boolean'];
    }

    /**
     * Get the immutable site request.
     *
     * @return BelongsTo
     */
    public function siteRequest(): BelongsTo
    {
        return $this->belongsTo(PortalSiteRequest::class, 'portal_site_request_id');
    }

    /**
     * Get the owning organization.
     *
     * @return BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Models::organization());
    }
}
