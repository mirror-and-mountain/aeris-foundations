<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\CustomerPortal\Exceptions\InvalidStripeEvent;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalBillingInvoice;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalStripeEvent;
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
        $request = PortalSiteRequest::where('stripe_subscription_id', $subscriptionId)->first();
        if (! $request && is_string($metadata['aeris_request_id'] ?? null)
            && ctype_digit($metadata['aeris_request_id'])) {
            $candidate = PortalSiteRequest::whereKey((int) $metadata['aeris_request_id'])->first();
            $expectedSite = $candidate?->site_id === null ? null : (string) $candidate->site_id;
            if ($candidate && ($metadata['aeris_organization_id'] ?? null) === (string) $candidate->organization_id
                && ($metadata['aeris_site_id'] ?? null) === $expectedSite) {
                $request = $candidate;
            }
        }
        $purchase = PortalPurchase::where('stripe_subscription_id', $subscriptionId)->first();
        if (! $request && $purchase) {
            $request = $purchase->siteRequest;
        }
        if (! $request) {
            return;
        }
        $account = PortalBillingAccount::where('organization_id', $request->organization_id)->first();
        $customerId = $object['customer'] ?? null;
        $isLive = str_starts_with($stripe->credentials(false)['secret_key'], 'sk_live_');
        if (! is_string($customerId) || ! preg_match('/\Acus_[A-Za-z0-9]+\z/', $customerId)
            || ! $account || $account->stripe_customer_id !== $customerId
            || $event['livemode'] !== $isLive) {
            throw new InvalidStripeEvent('Stripe subscription ownership mismatch.');
        }
        if ($request->stripe_subscription_id !== null && $request->stripe_subscription_id !== $subscriptionId) {
            throw new InvalidStripeEvent('Stripe subscription does not match the recorded request.');
        }
        $expectedSite = $request->site_id === null ? null : (string) $request->site_id;
        if ($request->stripe_subscription_id === null
            && (($metadata['aeris_request_id'] ?? null) !== (string) $request->id
                || ($metadata['aeris_organization_id'] ?? null) !== (string) $request->organization_id
                || ($metadata['aeris_site_id'] ?? null) !== $expectedSite)) {
            throw new InvalidStripeEvent('Stripe request metadata does not match.');
        }

        DB::transaction(function () use ($event, $type, $object, $subscriptionId, $request, $stripe): void {
            if (PortalStripeEvent::where('event_id', $event['id'])->exists()) {
                return;
            }
            $record = PortalSiteRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($record->billing_lease_expires_at?->isFuture()) {
                throw new RuntimeException('A billing lifecycle operation is already in progress.');
            }
            if ($record->stripe_subscription_id !== null && $record->stripe_subscription_id !== $subscriptionId) {
                throw new InvalidStripeEvent('Stripe subscription does not match the recorded request.');
            }
            PortalStripeEvent::create(['event_id' => $event['id'], 'event_type' => $type, 'processed_at' => now()]);
            $record->stripe_subscription_id = $subscriptionId;
            $wasCancelling = $record->cancellation_requested_at !== null;

            if (str_starts_with($type, 'customer.subscription.')) {
                $this->applySubscriptionEvent($record, $object);
            } else {
                $this->applyInvoiceEvent($record, $event, $type, $object, $subscriptionId, $stripe);
            }
            $record->saveOrFail();
            try {
                DB::transaction(fn () => app(CustomerBillingAlerts::class)->fromWebhook($record, $type, $object, $wasCancelling));
            } catch (Throwable $exception) {
                CustomerFailureLog::record('billing.alerts', $exception);
            }
        });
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
     * Apply subscription status, period and cancellation fields from Stripe.
     *
     * @param  PortalSiteRequest  $record  Request billing state.
     * @param  array<string, mixed>  $object  Stripe subscription.
     * @return void
     */
    private function applySubscriptionEvent(PortalSiteRequest $record, array $object): void
    {
        if (($object['id'] ?? null) !== $record->stripe_subscription_id
            || ! is_string($object['status'] ?? null)) {
            throw new InvalidStripeEvent('Invalid Stripe subscription event.');
        }
        $record->stripe_subscription_status = $object['status'];
        $periodEnd = $object['current_period_end'] ?? $object['items']['data'][0]['current_period_end'] ?? null;
        if (is_int($periodEnd)) {
            $record->billing_period_end = now()->setTimestamp($periodEnd);
        }
        if (($object['cancel_at_period_end'] ?? false) === true) {
            $record->cancellation_requested_at ??= now();
            $record->cancellation_effective_at = $record->billing_period_end;
            if ($record->billing_period_end !== null) {
                $record->billing_deletion_at = $record->billing_period_end->copy()->addDays($this->retentionDays());
            }
        } elseif (($object['cancel_at'] ?? null) === null && $record->cancellation_effective_at?->isFuture()) {
            $record->cancellation_requested_at = null;
            $record->cancellation_effective_at = null;
        }

        if ($object['status'] === 'unpaid') {
            $this->markPaymentIssue($record);
        } elseif ($object['status'] === 'canceled') {
            if ($record->cancellation_requested_at !== null) {
                $record->billing_status = 'cancelled';
                $record->cancellation_effective_at ??= now();
            } else {
                $this->markPaymentIssue($record);
            }
        } elseif ($object['status'] === 'active' && $record->billing_status === 'payment_issue') {
            $this->clearPaymentIssueIfResolved($record);
        }
        if ($record->cancellation_requested_at !== null && $record->cancellation_effective_at?->isPast()
            && $record->billing_status !== 'payment_issue') {
            $record->billing_status = 'cancelled';
        }
    }

    /**
     * Persist an invoice event, preserving newer event state and payment recovery.
     *
     * @param  PortalSiteRequest  $record  Request billing state.
     * @param  array<string, mixed>  $event  Verified Stripe event.
     * @param  string  $type  Invoice event type.
     * @param  array<string, mixed>  $object  Stripe invoice.
     * @param  string  $subscriptionId  Owning subscription.
     * @param  Stripe  $stripe  Stripe URL validator.
     * @return void
     */
    private function applyInvoiceEvent(PortalSiteRequest $record, array $event, string $type, array $object, string $subscriptionId, Stripe $stripe): void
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
                'portal_site_request_id' => $record->id, 'stripe_subscription_id' => $subscriptionId,
                'status' => $status, 'collection_method' => $collectionMethod, 'due_at' => $dueAt,
                'amount_due' => $amountDue, 'currency' => strtoupper($currency), 'hosted_invoice_url' => $url,
                'stripe_event_created' => $eventCreated,
            ]);
        }
        if ($type === 'invoice.paid' || $status === 'paid') {
            $this->clearPaymentIssueIfResolved($record);
        } elseif ($collectionMethod === 'send_invoice' && $status === 'open' && $dueAt?->isPast()) {
            $this->markPaymentIssue($record);
        }
    }

    /**
     * Record a payment issue and schedule deletion using the configured retention window.
     *
     * @param  PortalSiteRequest  $record  Affected request.
     * @return void
     */
    private function markPaymentIssue(PortalSiteRequest $record): void
    {
        if ($record->billing_issue_at === null) {
            $settings = app(CustomerSettings::class)->values();
            $days = $settings['retention_days'] ?? 30;
            $days = is_numeric($days) && (int) $days >= 1 && (int) $days <= 365 ? (int) $days : 30;
            $record->billing_issue_at = now();
            $record->billing_deletion_at = now()->addDays($days);
        }
        $record->billing_status = 'payment_issue';
    }

    /**
     * Clear payment delinquency only after no stored invoice remains overdue.
     *
     * @param  PortalSiteRequest  $record  Request being checked.
     * @return void
     */
    private function clearPaymentIssueIfResolved(PortalSiteRequest $record): void
    {
        $stillOverdue = $record->billingInvoices()->where('status', 'open')->where('collection_method', 'send_invoice')
            ->where('due_at', '<', now())->exists();
        if (! $stillOverdue && $record->billing_status === 'payment_issue') {
            $record->billing_status = 'active';
            $record->billing_issue_at = null;
            $record->billing_deletion_at = null;
        }
    }

    /**
     * Resolve the configured retention period for cancellation cleanup.
     *
     * @return int Retention in days.
     */
    private function retentionDays(): int
    {
        $days = app(CustomerSettings::class)->values()['retention_days'] ?? 30;

        return is_numeric($days) && (int) $days >= 1 && (int) $days <= 365 ? (int) $days : 30;
    }
}
