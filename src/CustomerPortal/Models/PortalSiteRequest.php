<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use MM\Aeris\CustomerPortal\ServiceTypes\WebHosting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Models;

class PortalSiteRequest extends Model
{
    protected $fillable = ['organization_id', 'portal_user_id', 'portal_plan_id', 'site_id', 'slug', 'application', 'title',
        'admin_user', 'admin_email', 'plan_snapshot', 'status', 'notification_status', 'review_note',
        'terms_approval_required', 'terms_approved_by', 'terms_approved_at', 'approved_terms_token',
        'billing_deletion_at', 'billing_operation_started_at', 'billing_lease_token', 'billing_lease_expires_at', 'billing_retry_at',
        'billing_stopped_at', 'billing_stop_reason', 'billing_stopped_environments', 'billing_recovery_note',
        'plan_environments_completed_at', 'plan_environments_retry_at'];

    /**
     * Give every plan order exactly one service subscription holding its billing state, linked to the ordered plan.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::created(function (PortalSiteRequest $request): void {
            if ($request->portal_plan_id === null) {
                return;
            }
            $request->subscription()->create([
                'service_type' => PortalPlan::whereKey($request->portal_plan_id)->value('service_type') ?? WebHosting::ID,
                'organization_id' => $request->organization_id, 'portal_plan_id' => $request->portal_plan_id, 'title' => $request->title,
            ]);
        });
    }

    /**
     * Cast the immutable requested terms.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['plan_snapshot' => 'array', 'terms_approval_required' => 'boolean', 'terms_approved_at' => 'datetime',
            'billing_deletion_at' => 'datetime',
            'billing_operation_started_at' => 'datetime', 'billing_lease_expires_at' => 'datetime',
            'billing_retry_at' => 'datetime', 'billing_stopped_at' => 'datetime', 'billing_stopped_environments' => 'array',
            'plan_environments_completed_at' => 'datetime', 'plan_environments_retry_at' => 'datetime'];
    }

    /**
     * Report whether this order is paid by emailed Stripe invoices rather than a card subscription.
     *
     * @return bool
     */
    public function paysByInvoice(): bool
    {
        return $this->subscription?->paysByInvoice() === true;
    }

    /**
     * Report whether this order starts without card checkout: invoice and complimentary orders.
     *
     * @return bool
     */
    public function paidWithoutCheckout(): bool
    {
        return $this->subscription?->paidWithoutCheckout() === true;
    }

    /**
     * Get the service subscription that carries this order's billing state.
     *
     * @return MorphOne
     */
    public function subscription(): MorphOne
    {
        return $this->morphOne(ServiceSubscription::class, 'subject');
    }

    /**
     * Get the plan this order was placed on.
     *
     * @return BelongsTo
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PortalPlan::class, 'portal_plan_id');
    }

    /**
     * Identify the exact request terms displayed for customer approval.
     *
     * @return string SHA-256 hash of the recorded terms.
     */
    public function termsToken(): string
    {
        return hash('sha256', json_encode($this->plan_snapshot, JSON_THROW_ON_ERROR));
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
     * Find the provisioned site, if it still exists.
     *
     * @return BelongsTo
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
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

    /**
     * List Stripe invoices associated with this request's subscription, kept per request for customer invoice history.
     *
     * @return HasMany
     */
    public function billingInvoices(): HasMany
    {
        return $this->hasMany(PortalBillingInvoice::class);
    }
}
