<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\CustomerPortal\Exceptions\InvalidStripeEvent;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalBillingInvoice;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use RuntimeException;

class ServiceSubscriptionSync
{
    /**
     * Fetch one subscription from Stripe and apply its status, period and cancellation state.
     *
     * @param  ServiceSubscription  $subscription  Subscription to refresh.
     * @return void
     */
    public function sync(ServiceSubscription $subscription): void
    {
        $subscriptionId = $subscription->stripe_subscription_id;
        if ($subscription->isComplimentary() || ! is_string($subscriptionId) || ! preg_match('/\Asub_[A-Za-z0-9]+\z/', $subscriptionId)) {
            throw new RuntimeException('This subscription is not billed through Stripe.');
        }
        $stripe = app(Stripe::class);
        $isLive = str_starts_with($stripe->credentials(false)['secret_key'], 'sk_live_');
        $object = $stripe->request('GET', '/subscriptions/'.$subscriptionId, requireEnabled: false);
        $customerId = PortalBillingAccount::where('organization_id', $subscription->organization_id)->value('stripe_customer_id');
        if (($object['id'] ?? null) !== $subscriptionId || ! is_string($object['status'] ?? null)
            || ($object['livemode'] ?? null) !== $isLive || ($customerId !== null && ($object['customer'] ?? null) !== $customerId)) {
            throw new RuntimeException('Stripe subscription ownership could not be confirmed.');
        }

        DB::transaction(function () use ($subscription, $subscriptionId, $object): void {
            $request = $subscription->subject_type === (new PortalSiteRequest)->getMorphClass()
                ? PortalSiteRequest::whereKey($subscription->subject_id)->lockForUpdate()->first() : null;
            if ($request?->billing_lease_expires_at?->isFuture()) {
                throw new RuntimeException('A billing lifecycle operation is already in progress.');
            }
            $record = ServiceSubscription::whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            if ($record->stripe_subscription_id !== $subscriptionId) {
                throw new RuntimeException('The recorded Stripe subscription changed during sync.');
            }
            $this->apply($record, $object, $request);
            $record->saveOrFail();
            $request?->saveOrFail();
        });
    }

    /**
     * Apply Stripe subscription status, period end and scheduled or removed cancellation to Aeris state.
     *
     * @param  ServiceSubscription  $subscription  Locked subscription whose Stripe ID is already recorded.
     * @param  array<string, mixed>  $object  Stripe subscription object.
     * @param  PortalSiteRequest|null  $request  Locked site order whose retention deadline follows billing, if any.
     * @return void
     */
    public function apply(ServiceSubscription $subscription, array $object, ?PortalSiteRequest $request = null): void
    {
        if (($object['id'] ?? null) !== $subscription->stripe_subscription_id || ! is_string($object['status'] ?? null)) {
            throw new InvalidStripeEvent('Invalid Stripe subscription event.');
        }
        $subscription->stripe_subscription_status = $object['status'];
        $periodEnd = $object['current_period_end'] ?? $object['items']['data'][0]['current_period_end'] ?? null;
        if (is_int($periodEnd)) {
            $subscription->billing_period_end = now()->setTimestamp($periodEnd);
        }
        $cancelAt = is_int($object['cancel_at'] ?? null) ? $object['cancel_at'] : null;
        if (($object['cancel_at_period_end'] ?? false) === true || $cancelAt !== null) {
            $subscription->cancellation_requested_at ??= now();
            $subscription->cancellation_effective_at = $cancelAt !== null ? now()->setTimestamp($cancelAt) : $subscription->billing_period_end;
            if ($request && $subscription->cancellation_effective_at !== null) {
                $request->billing_deletion_at = $subscription->cancellation_effective_at->copy()->addDays($this->retentionDays());
            }
        } elseif ($object['status'] !== 'canceled'
            && ($subscription->cancellation_requested_at !== null || $subscription->cancellation_effective_at !== null)) {
            $subscription->cancellation_requested_at = null;
            $subscription->cancellation_effective_at = null;
            if ($request && $subscription->billing_issue_at === null) {
                $request->billing_deletion_at = null;
            }
        }

        if ($object['status'] === 'unpaid') {
            $this->markPaymentIssue($subscription, $request);
        } elseif ($object['status'] === 'canceled') {
            if ($subscription->cancellation_requested_at !== null) {
                $subscription->billing_status = 'cancelled';
                $subscription->cancellation_effective_at ??= now();
            } else {
                $this->markPaymentIssue($subscription, $request);
            }
        } elseif ($object['status'] === 'active' && $subscription->billing_status === 'payment_issue') {
            $this->clearPaymentIssueIfResolved($subscription, $request);
        }
        if ($subscription->cancellation_requested_at !== null && $subscription->cancellation_effective_at?->isPast()
            && $subscription->billing_status !== 'payment_issue') {
            $subscription->billing_status = 'cancelled';
        }
        $subscription->stripe_synced_at = now();
    }

    /**
     * Record a payment issue and schedule deletion using the configured retention window.
     *
     * @param  ServiceSubscription  $subscription  Affected subscription.
     * @param  PortalSiteRequest|null  $request  Site order whose retention deadline starts, if any.
     * @return void
     */
    public function markPaymentIssue(ServiceSubscription $subscription, ?PortalSiteRequest $request = null): void
    {
        if ($subscription->billing_issue_at === null) {
            $subscription->billing_issue_at = now();
            if ($request) {
                $request->billing_deletion_at = now()->addDays($this->retentionDays());
            }
        }
        $subscription->billing_status = 'payment_issue';
    }

    /**
     * Clear payment delinquency only after no stored invoice remains overdue.
     *
     * @param  ServiceSubscription  $subscription  Subscription being checked.
     * @param  PortalSiteRequest|null  $request  Site order whose retention deadline is lifted, if any.
     * @return void
     */
    public function clearPaymentIssueIfResolved(ServiceSubscription $subscription, ?PortalSiteRequest $request = null): void
    {
        $stillOverdue = PortalBillingInvoice::where('service_subscription_id', $subscription->id)->where('status', 'open')
            ->where('collection_method', 'send_invoice')->where('due_at', '<', now())->exists();
        if (! $stillOverdue && $subscription->billing_status === 'payment_issue') {
            $subscription->billing_status = 'active';
            $subscription->billing_issue_at = null;
            if ($request) {
                $request->billing_deletion_at = null;
            }
        }
    }

    /**
     * Resolve the configured retention period for cancellation and payment cleanup.
     *
     * @return int Retention in days.
     */
    public function retentionDays(): int
    {
        $days = app(CustomerSettings::class)->retentionDays();

        return $days >= 1 && $days <= 365 ? $days : 30;
    }
}
