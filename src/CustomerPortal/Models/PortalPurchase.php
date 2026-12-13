<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Builder;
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
     * Count reservations not already represented by an organization site.
     *
     * @param  Builder<PortalPurchase>  $query  Purchase query.
     * @param  int  $organization  Owning organization.
     * @param  string|null  $exceptHoldId  Reservation being converted into a site.
     * @return Builder<PortalPurchase>
     */
    public function scopeReservedSiteSlots(Builder $query, int $organization, ?string $exceptHoldId = null): Builder
    {
        return $query->where('organization_id', $organization)->whereNotNull('reserved_slug')
            ->whereHas('siteRequest', fn ($request) => $request->whereNull('site_id'))
            ->when($exceptHoldId !== null, fn ($query) => $query->where('hold_id', '!=', $exceptHoldId));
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
