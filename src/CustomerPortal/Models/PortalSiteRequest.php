<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use MM\Aeris\Support\Models;

class PortalSiteRequest extends Model
{
    protected $fillable = ['organization_id', 'portal_user_id', 'portal_plan_id', 'site_id', 'slug', 'title',
        'admin_user', 'admin_email', 'plan_snapshot', 'status', 'notification_status', 'review_note'];

    /**
     * Cast the immutable requested terms.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['plan_snapshot' => 'array'];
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

    /**
     * Find the paid order associated with this request, if any.
     *
     * @return HasOne
     */
    public function purchase(): HasOne
    {
        return $this->hasOne(PortalPurchase::class);
    }
}
