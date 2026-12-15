<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Support\Models;

class ServiceOffer extends Model
{
    protected $fillable = ['service_type', 'organization_id', 'portal_plan_id', 'portal_user_id', 'created_by',
        'period', 'details', 'state', 'portal_purchase_id'];

    /**
     * Cast the service-specific order details, such as a WordPress site title and slug.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    /**
     * Get the organization the offer was prepared for.
     *
     * @return BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Models::organization());
    }

    /**
     * Get the offered plan.
     *
     * @return BelongsTo
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PortalPlan::class, 'portal_plan_id');
    }

    /**
     * Get the owner the offer was sent to.
     *
     * @return BelongsTo
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(PortalUser::class, 'portal_user_id');
    }

    /**
     * Get the order placed when the owner accepted the offer.
     *
     * @return BelongsTo
     */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(PortalPurchase::class, 'portal_purchase_id');
    }
}
