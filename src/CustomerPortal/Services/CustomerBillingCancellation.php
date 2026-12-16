<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use RuntimeException;

class CustomerBillingCancellation
{
    /**
     * Schedule cancellation of one organization's paid subscription at its period end.
     *
     * @param  string  $organizationId  Organization identifier.
     * @param  int  $requestId  Site request identifier.
     * @return void
     */
    public function cancelAtPeriodEnd(string $organizationId, int $requestId): void
    {
        $lease = (string) Str::uuid();
        $record = DB::transaction(function () use ($organizationId, $requestId, $lease): ?PortalSiteRequest {
            $request = PortalSiteRequest::where('organization_id', $organizationId)->lockForUpdate()->findOrFail($requestId);
            $subscription = $request->subscription;
            if (! $subscription || $subscription->isComplimentary()) {
                throw new RuntimeException('No paid subscription is attached to this site.');
            }
            if ($subscription->cancellation_requested_at !== null && $subscription->cancellation_effective_at?->isFuture()) {
                return null;
            }
            if ($request->billing_lease_expires_at?->isFuture()) {
                throw new RuntimeException('A billing operation is already in progress.');
            }
            $request->billing_lease_token = $lease;
            $request->billing_lease_expires_at = now()->addMinutes(2);
            $request->saveOrFail();

            return $request->load('organization');
        });
        if (! $record) {
            return;
        }

        try {
            $purchase = PortalPurchase::where('portal_site_request_id', $record->id)->first();
            $subscriptionId = $record->subscription->stripe_subscription_id ?? $purchase?->stripe_subscription_id;
            if (! is_string($subscriptionId) || ! preg_match('/\Asub_[A-Za-z0-9]+\z/', $subscriptionId)) {
                throw new RuntimeException('No confirmed Stripe subscription is attached to this site.');
            }
            $account = PortalBillingAccount::where('organization_id', $organizationId)->firstOrFail();
            $stripe = app(Stripe::class);
            $current = $stripe->request('GET', '/subscriptions/'.$subscriptionId);
            $this->assertSubscription($current, $subscriptionId, $account->stripe_customer_id);
            if (($current['status'] ?? null) === 'canceled') {
                $result = $current;
            } elseif (($current['cancel_at_period_end'] ?? false) === true) {
                $result = $current;
            } else {
                $result = $stripe->request('POST', '/subscriptions/'.$subscriptionId, ['cancel_at_period_end' => 'true'],
                    'aeris-cancel-subscription-'.$record->id);
            }
            $this->assertSubscription($result, $subscriptionId, $account->stripe_customer_id);
            if (($result['cancel_at_period_end'] ?? false) !== true && ($result['status'] ?? null) !== 'canceled') {
                throw new RuntimeException('Stripe did not confirm cancellation at the end of the billing period.');
            }
            $periodEnd = $result['cancel_at'] ?? $result['current_period_end'] ?? $result['items']['data'][0]['current_period_end'] ?? null;
            DB::transaction(function () use ($record, $lease, $subscriptionId, $result, $periodEnd): void {
                $request = PortalSiteRequest::whereKey($record->id)->lockForUpdate()->firstOrFail();
                if ($request->billing_lease_token !== $lease) {
                    throw new RuntimeException('The billing operation lease changed.');
                }
                $subscription = ServiceSubscription::whereKey($request->subscription->id)->lockForUpdate()->firstOrFail();
                $subscription->update(['stripe_subscription_id' => $subscriptionId,
                    'stripe_subscription_status' => $result['status'],
                    'cancellation_requested_at' => $subscription->cancellation_requested_at ?? now(),
                    'cancellation_effective_at' => is_int($periodEnd) ? now()->setTimestamp($periodEnd) : $subscription->cancellation_effective_at,
                    'billing_status' => ($result['status'] ?? null) === 'canceled' ? 'cancelled' : $subscription->billing_status,
                    'stripe_synced_at' => now()]);
                $request->update(['billing_deletion_at' => is_int($periodEnd)
                        ? now()->setTimestamp($periodEnd)->addDays($this->retentionDays()) : $request->billing_deletion_at,
                    'billing_recovery_note' => null]);
            });
        } finally {
            PortalSiteRequest::whereKey($record->id)->where('billing_lease_token', $lease)
                ->update(['billing_lease_token' => null, 'billing_lease_expires_at' => null]);
        }
    }

    /**
     * Confirm a subscription response is the exact customer's Stripe object.
     *
     * @param  array<string, mixed>  $subscription  Stripe response.
     * @param  string  $subscriptionId  Expected subscription.
     * @param  string  $customerId  Expected customer.
     * @return void
     */
    private function assertSubscription(array $subscription, string $subscriptionId, string $customerId): void
    {
        $isLive = str_starts_with(app(Stripe::class)->credentials()['secret_key'], 'sk_live_');
        if (($subscription['id'] ?? null) !== $subscriptionId || ($subscription['customer'] ?? null) !== $customerId
            || ($subscription['livemode'] ?? null) !== $isLive || ! is_string($subscription['status'] ?? null)) {
            throw new RuntimeException('Stripe subscription ownership could not be confirmed.');
        }
    }

    /**
     * Resolve the configured retention period for cancellation cleanup.
     *
     * @return int Retention in days.
     */
    private function retentionDays(): int
    {
        $days = app(CustomerSettings::class)->retentionDays();

        return is_numeric($days) && (int) $days >= 1 && (int) $days <= 365 ? (int) $days : 30;
    }
}
