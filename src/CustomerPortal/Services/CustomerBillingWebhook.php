<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\CustomerPortal\Exceptions\InvalidStripeEvent;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalBillingInvoice;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalStripeEvent;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use RuntimeException;
use Throwable;

class CustomerBillingWebhook
{
    /**
     * Identify invoice and subscription events handled by Aeris billing.
     *
     * @param  string  $type  Stripe event type.
     * @return bool Whether this service supports the event.
     */
    public function supports(string $type): bool
    {
        return in_array($type, [
            'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted',
            'invoice.created', 'invoice.finalized', 'invoice.finalization_failed', 'invoice.paid',
            'invoice.payment_failed', 'invoice.voided', 'invoice.marked_uncollectible', 'invoice.overdue',
        ], true);
    }

    /**
     * Verify an event belongs to an organization's recorded subscription and persist its state.
     *
     * @param  array<string, mixed>  $event  Verified Stripe event.
     * @param  string  $type  Event type.
     * @param  array<string, mixed>  $object  Event object.
     * @param  Stripe  $stripe  Stripe API configuration and URL validator.
     * @return void
     */
    public function process(array $event, string $type, array $object, Stripe $stripe): void
    {
        if (PortalStripeEvent::where('event_id', $event['id'])->exists()) {
            return;
        }
        $subscriptionId = $this->subscriptionId($object);
        if ($subscriptionId === null) {
            return;
        }
        $metadata = $this->metadata($object);
        $subscription = $this->resolve($subscriptionId, $metadata);
        if (! $subscription) {
            return;
        }
        $account = PortalBillingAccount::where('organization_id', $subscription->organization_id)->first();
        $customerId = $object['customer'] ?? null;
        $isLive = str_starts_with($stripe->credentials(false)['secret_key'], 'sk_live_');
        if (! is_string($customerId) || ! preg_match('/\Acus_[A-Za-z0-9]+\z/', $customerId)
            || ! $account || $account->stripe_customer_id !== $customerId
            || $event['livemode'] !== $isLive) {
            throw new InvalidStripeEvent('Stripe subscription ownership mismatch.');
        }

        DB::transaction(function () use ($event, $type, $object, $subscriptionId, $subscription, $stripe): void {
            if (PortalStripeEvent::where('event_id', $event['id'])->exists()) {
                return;
            }
            $request = $subscription->subject_type === (new PortalSiteRequest)->getMorphClass()
                ? PortalSiteRequest::whereKey($subscription->subject_id)->lockForUpdate()->first() : null;
            if ($request?->billing_lease_expires_at?->isFuture()) {
                throw new RuntimeException('A billing lifecycle operation is already in progress.');
            }
            $record = ServiceSubscription::whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            if ($record->stripe_subscription_id !== null && $record->stripe_subscription_id !== $subscriptionId) {
                throw new InvalidStripeEvent('Stripe subscription does not match the recorded subscription.');
            }
            PortalStripeEvent::create(['event_id' => $event['id'], 'event_type' => $type, 'processed_at' => now()]);
            $record->stripe_subscription_id = $subscriptionId;
            $wasCancelling = $record->cancellation_requested_at !== null;

            if (str_starts_with($type, 'customer.subscription.')) {
                app(ServiceSubscriptionSync::class)->apply($record, $object, $request);
            } else {
                $this->applyInvoiceEvent($record, $request, $event, $type, $object, $subscriptionId, $stripe);
            }
            $record->saveOrFail();
            $request?->saveOrFail();
            try {
                DB::transaction(fn () => app(CustomerBillingAlerts::class)->fromWebhook($record, $type, $object, $wasCancelling));
            } catch (Throwable $exception) {
                CustomerFailureLog::record('billing.alerts', $exception);
            }
        });
    }

    /**
     * Find the Aeris subscription by its recorded Stripe ID, then by the identity Aeris wrote into Stripe metadata.
     *
     * @param  string  $subscriptionId  Stripe subscription identifier.
     * @param  array<string, mixed>  $metadata  Subscription metadata from the event.
     * @return ServiceSubscription|null Matching subscription, if Aeris owns it.
     */
    private function resolve(string $subscriptionId, array $metadata): ?ServiceSubscription
    {
        $subscription = ServiceSubscription::where('stripe_subscription_id', $subscriptionId)->first();
        if ($subscription) {
            return $subscription;
        }
        $id = $metadata['aeris_subscription_id'] ?? null;
        if (is_string($id) && ctype_digit($id)) {
            $candidate = ServiceSubscription::whereKey((int) $id)->first();
            if ($candidate && $candidate->stripe_subscription_id === null
                && ($metadata['aeris_organization_id'] ?? null) === (string) $candidate->organization_id
                && ($metadata['aeris_service_type'] ?? null) === $candidate->service_type) {
                return $candidate;
            }
        }
        $request = PortalPurchase::where('stripe_subscription_id', $subscriptionId)->first()?->siteRequest;
        $subscription = $request?->subscription;

        return $subscription && in_array($subscription->stripe_subscription_id, [null, $subscriptionId], true) ? $subscription : null;
    }

    /**
     * Resolve the subscription ID from legacy and current Stripe invoice object shapes.
     *
     * @param  array<string, mixed>  $object  Invoice or subscription event object.
     * @return string|null Valid subscription ID, if present.
     */
    private function subscriptionId(array $object): ?string
    {
        $id = $object['id'] ?? null;
        $subscription = str_starts_with((string) $id, 'sub_')
            ? $id
            : ($object['subscription'] ?? $object['parent']['subscription_details']['subscription'] ?? null);

        if ($subscription === null) {
            return null;
        }
        if (! is_string($subscription) || ! preg_match('/\Asub_[A-Za-z0-9]+\z/', $subscription)) {
            throw new InvalidStripeEvent('Invalid Stripe subscription ID.');
        }

        return $subscription;
    }

    /**
     * Extract Aeris metadata from subscription or invoice subscription details.
     *
     * @param  array<string, mixed>  $object  Stripe event object.
     * @return array<string, mixed> Subscription metadata.
     */
    private function metadata(array $object): array
    {
        $metadata = $object['metadata'] ?? $object['subscription_details']['metadata']
            ?? $object['parent']['subscription_details']['metadata'] ?? [];

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * Persist an invoice event, preserving newer event state and payment recovery.
     *
     * @param  ServiceSubscription  $record  Locked subscription billing state.
     * @param  PortalSiteRequest|null  $request  Locked site order whose retention deadline follows billing, if any.
     * @param  array<string, mixed>  $event  Verified Stripe event.
     * @param  string  $type  Invoice event type.
     * @param  array<string, mixed>  $object  Stripe invoice.
     * @param  string  $subscriptionId  Owning subscription.
     * @param  Stripe  $stripe  Stripe URL validator.
     * @return void
     */
    private function applyInvoiceEvent(ServiceSubscription $record, ?PortalSiteRequest $request, array $event, string $type, array $object, string $subscriptionId, Stripe $stripe): void
    {
        $invoiceId = $object['id'] ?? null;
        $status = $object['status'] ?? null;
        $collectionMethod = $object['collection_method'] ?? null;
        $amountDue = $object['amount_due'] ?? null;
        $currency = $object['currency'] ?? null;
        if (! is_string($invoiceId) || ! preg_match('/\Ain_[A-Za-z0-9]+\z/', $invoiceId)
            || ! is_string($status) || ! is_string($collectionMethod)
            || ! is_int($amountDue) || $amountDue < 0
            || ! is_string($currency) || ! preg_match('/\A[a-z]{3}\z/i', $currency)) {
            throw new InvalidStripeEvent('Invalid Stripe invoice event.');
        }
        $dueAt = is_int($object['due_date'] ?? null) ? now()->setTimestamp($object['due_date']) : null;
        $url = is_string($object['hosted_invoice_url'] ?? null)
            ? $stripe->hostedUrl($object['hosted_invoice_url'], 'invoice.stripe.com') : null;
        $invoice = PortalBillingInvoice::where('stripe_invoice_id', $invoiceId)->lockForUpdate()->first();
        $eventCreated = is_int($event['created'] ?? null) ? $event['created'] : null;
        if (! $invoice || $invoice->stripe_event_created === null || $eventCreated === null
            || $eventCreated >= $invoice->stripe_event_created) {
            PortalBillingInvoice::updateOrCreate(['stripe_invoice_id' => $invoiceId], [
                'portal_site_request_id' => $request?->id, 'service_subscription_id' => $record->id, 'stripe_subscription_id' => $subscriptionId,
                'status' => $status, 'collection_method' => $collectionMethod, 'due_at' => $dueAt,
                'amount_due' => $amountDue, 'currency' => strtoupper($currency), 'hosted_invoice_url' => $url,
                'stripe_event_created' => $eventCreated,
            ]);
        }
        if ($type === 'invoice.paid' || $status === 'paid') {
            app(ServiceSubscriptionSync::class)->clearPaymentIssueIfResolved($record, $request);
        } elseif ($collectionMethod === 'send_invoice' && $status === 'open' && $dueAt?->isPast()) {
            app(ServiceSubscriptionSync::class)->markPaymentIssue($record, $request);
        }
    }
}
