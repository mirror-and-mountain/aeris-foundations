<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;

class ServicePlanChange extends Model
{
    public const ACTIVE_STATES = ['queued', 'resizing', 'moving', 'billing'];

    protected $fillable = ['service_subscription_id', 'portal_site_request_id', 'site_id', 'from_plan_id', 'to_plan_id',
        'previous_terms', 'terms', 'method', 'destination_worker_id', 'site_recovery_id', 'progress', 'state', 'error',
        'requested_by', 'requested_by_id', 'retry_at', 'applied_at', 'completed_at'];

    /**
     * Cast recorded terms, progress and timestamps.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['previous_terms' => 'array', 'terms' => 'array', 'progress' => 'array',
            'retry_at' => 'datetime', 'applied_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    /**
     * Report whether the change still holds the site.
     *
     * @return bool
     */
    public function active(): bool
    {
        return in_array($this->state, self::ACTIVE_STATES, true);
    }

    /**
     * Get the site order whose terms change.
     *
     * @return BelongsTo
     */
    public function siteRequest(): BelongsTo
    {
        return $this->belongsTo(PortalSiteRequest::class, 'portal_site_request_id');
    }

    /**
     * Get the billed subscription.
     *
     * @return BelongsTo
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(ServiceSubscription::class, 'service_subscription_id');
    }

    /**
     * Get the changed site.
     *
     * @return BelongsTo
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Get the plan the site leaves.
     *
     * @return BelongsTo
     */
    public function fromPlan(): BelongsTo
    {
        return $this->belongsTo(PortalPlan::class, 'from_plan_id');
    }

    /**
     * Get the plan the site joins.
     *
     * @return BelongsTo
     */
    public function toPlan(): BelongsTo
    {
        return $this->belongsTo(PortalPlan::class, 'to_plan_id');
    }

    /**
     * Get the whole-site move used when the site changes server.
     *
     * @return BelongsTo
     */
    public function recovery(): BelongsTo
    {
        return $this->belongsTo(SiteRecovery::class, 'site_recovery_id');
    }
}
