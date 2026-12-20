<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Support\Models;

class ServiceSubscription extends Model
{
    public const PAYMENT_METHODS = ['subscription', 'invoice', 'complimentary'];

    protected $fillable = ['service_type', 'organization_id', 'portal_plan_id', 'subject_type', 'subject_id', 'title',
        'payment_method', 'stripe_subscription_id', 'stripe_product_id', 'stripe_subscription_status', 'billing_status',
        'invoice_due_days', 'billing_issue_at', 'billing_period_end', 'cancellation_requested_at', 'cancellation_effective_at',
        'billing_error', 'stripe_synced_at'];

    /**
     * Retain the currency lock after a paid Stripe subscription is recorded.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::saving(function (self $subscription): void {
            if ($subscription->isDirty('stripe_subscription_id') && $subscription->stripe_subscription_id !== null
                && ! $subscription->isComplimentary()) {
                app(InstanceCurrency::class)->recordSale();
            }
        });
    }

    /**
     * Cast subscription billing timestamps.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['invoice_due_days' => 'integer', 'billing_issue_at' => 'datetime', 'billing_period_end' => 'datetime',
            'cancellation_requested_at' => 'datetime', 'cancellation_effective_at' => 'datetime', 'stripe_synced_at' => 'datetime'];
    }

    /**
     * Report whether this subscription is paid by emailed Stripe invoices rather than a card subscription.
     *
     * @return bool
     */
    public function paysByInvoice(): bool
    {
        return $this->payment_method === 'invoice';
    }

    /**
     * Report whether the service starts without card checkout: invoice and complimentary subscriptions.
     *
     * @return bool
     */
    public function paidWithoutCheckout(): bool
    {
        return in_array($this->payment_method, ['invoice', 'complimentary'], true);
    }

    /**
     * Report whether the operator granted this service without charging.
     *
     * @return bool
     */
    public function isComplimentary(): bool
    {
        return $this->payment_method === 'complimentary';
    }

    /**
     * Link to this subscription in the Stripe dashboard for the realm Aeris is configured for.
     *
     * @param  bool  $live  Whether Aeris uses live Stripe keys.
     * @return string|null Dashboard URL, or null when no Stripe subscription is recorded.
     */
    public function stripeDashboardUrl(bool $live): ?string
    {
        if (! is_string($this->stripe_subscription_id) || ! preg_match('/\Asub_[A-Za-z0-9]+\z/', $this->stripe_subscription_id)) {
            return null;
        }

        return 'https://dashboard.stripe.com/'.($live ? '' : 'test/').'subscriptions/'.$this->stripe_subscription_id;
    }

    /**
     * Get the subscribing organization.
     *
     * @return BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Models::organization());
    }

    /**
     * Get the plan the subscription was ordered on; subscribed plans cannot be deleted.
     *
     * @return BelongsTo
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PortalPlan::class, 'portal_plan_id');
    }

    /**
     * Get the service record this subscription pays for, such as a WordPress hosting order.
     *
     * @return MorphTo
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * List Stripe invoices recorded for this subscription.
     *
     * @return HasMany
     */
    public function billingInvoices(): HasMany
    {
        return $this->hasMany(PortalBillingInvoice::class);
    }
}
