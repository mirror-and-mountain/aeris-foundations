<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PortalBillingInvoice extends Model
{
    protected $guarded = [];

    /**
     * Cast the Stripe due date.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['due_at' => 'datetime'];
    }

    /**
     * Resolve the Aeris request whose subscription owns this invoice.
     *
     * @return BelongsTo
     */
    public function siteRequest(): BelongsTo
    {
        return $this->belongsTo(PortalSiteRequest::class, 'portal_site_request_id');
    }

    /**
     * Resolve the service subscription that issued this invoice.
     *
     * @return BelongsTo
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(ServiceSubscription::class, 'service_subscription_id');
    }
}
