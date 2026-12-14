<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Models;

class PortalSiteRequest extends Model
{
    protected $fillable = ['organization_id', 'portal_user_id', 'portal_plan_id', 'site_id', 'slug', 'title',
        'admin_user', 'admin_email', 'plan_snapshot', 'status', 'notification_status', 'review_note',
        'terms_approval_required', 'terms_approved_by', 'terms_approved_at', 'approved_terms_token',
        'stripe_subscription_id', 'stripe_product_id', 'stripe_subscription_status', 'billing_status', 'invoice_due_days', 'billing_issue_at',
        'billing_period_end', 'cancellation_requested_at', 'cancellation_effective_at', 'billing_deletion_at',
        'billing_operation_started_at', 'billing_lease_token', 'billing_lease_expires_at', 'billing_retry_at',
        'billing_stopped_at', 'billing_stop_reason', 'billing_stopped_environments', 'billing_recovery_note', 'billing_error',
        'plan_environments_completed_at', 'plan_environments_retry_at', 'payment_method'];

    /**
     * Cast the immutable requested terms.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['plan_snapshot' => 'array', 'terms_approval_required' => 'boolean', 'terms_approved_at' => 'datetime',
            'billing_issue_at' => 'datetime', 'billing_period_end' => 'datetime', 'cancellation_requested_at' => 'datetime',
            'cancellation_effective_at' => 'datetime', 'billing_deletion_at' => 'datetime',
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
        return $this->payment_method === 'invoice';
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
     * List Stripe invoices associated with this request's subscription.
     *
     * @return HasMany
     */
    public function billingInvoices(): HasMany
    {
        return $this->hasMany(PortalBillingInvoice::class);
    }
}
