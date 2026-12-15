<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalBillingInvoice;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use RuntimeException;
use Throwable;

class CustomerBillingLifecycle
{
    /**
     * Reconcile every known request and purchase subscription with Stripe.
     *
     * @return void
     */
    public function run(): void
    {
        PortalSiteRequest::query()->whereHas('subscription', fn (Builder $query) => $query->whereNotNull('stripe_subscription_id')
            ->where('billing_status', '!=', 'deleted'))
            ->where(fn (Builder $query) => $query->whereNull('billing_retry_at')->orWhere('billing_retry_at', '<=', now()))
            ->orderBy('id')->chunkById(50, function ($requests): void {
                foreach ($requests as $request) {
                    $this->reconcile($request->id);
                }
            });
    }

    /**
     * Refresh one subscription and its invoices before applying payment state.
     *
     * @param  int  $requestId  Site request identifier.
     * @return void
     */
    public function reconcile(int $requestId): void
    {
        $lease = (string) Str::uuid();
        $record = DB::transaction(function () use ($requestId, $lease): ?PortalSiteRequest {
            $request = PortalSiteRequest::whereKey($requestId)->lockForUpdate()->first();
            if (! $request || $request->subscription?->stripe_subscription_id === null || $request->subscription->billing_status === 'deleted'
                || ($request->billing_lease_expires_at?->isFuture() ?? false)) {
                return null;
            }
            $request->billing_lease_token = $lease;
            $request->billing_lease_expires_at = now()->addMinutes(2);
            $request->saveOrFail();

            return $request->load('organization', 'subscription');
        });
        if (! $record) {
            return;
        }

        try {
            $account = PortalBillingAccount::where('organization_id', $record->organization_id)->firstOrFail();
            $stripe = app(Stripe::class);
            $credentials = $stripe->credentials(false);
            $subscription = $stripe->request('GET', '/subscriptions/'.$record->subscription->stripe_subscription_id, requireEnabled: false);
            $this->validateSubscription($subscription, $record, $account->stripe_customer_id,
                str_starts_with($credentials['secret_key'], 'sk_live_'));
            $invoices = $this->allSubscriptionInvoices($stripe, $record, $account->stripe_customer_id);
            $overdue = false;
            foreach ($invoices as $invoice) {
                $this->saveInvoice($record, $invoice);
                $overdue = $overdue || (($invoice['status'] ?? null) === 'open'
                    && ($invoice['collection_method'] ?? null) === 'send_invoice'
                    && is_int($invoice['due_date'] ?? null) && $invoice['due_date'] < now()->timestamp);
            }
            $this->saveSubscriptionState($record, $subscription, $overdue, $lease);
        } catch (Throwable $exception) {
            PortalSiteRequest::whereKey($record->id)->where('billing_lease_token', $lease)
                ->update(['billing_retry_at' => now()->addMinutes(5),
                    'billing_recovery_note' => 'Stripe billing state could not be confirmed.']);
            CustomerFailureLog::record('request-billing.reconcile', $exception);
        } finally {
            PortalSiteRequest::whereKey($record->id)->where('billing_lease_token', $lease)
                ->update(['billing_lease_token' => null, 'billing_lease_expires_at' => null]);
        }
    }

    /**
     * Follow Stripe pagination and validate invoices for this subscription only.
     *
     * @param  Stripe  $stripe  Stripe API client.
     * @param  PortalSiteRequest  $record  Request snapshot.
     * @param  string  $customerId  Expected customer.
     * @return array<int, array<string, mixed>> Validated Stripe invoices.
     */
    private function allSubscriptionInvoices(Stripe $stripe, PortalSiteRequest $record, string $customerId): array
    {
        $invoices = [];
        $seen = [];
        $startingAfter = null;
        for ($page = 0; $page < 100; $page++) {
            $parameters = ['subscription' => $record->subscription->stripe_subscription_id, 'limit' => 100];
            if ($startingAfter !== null) {
                $parameters['starting_after'] = $startingAfter;
            }
            $result = $stripe->request('GET', '/invoices', $parameters, requireEnabled: false);
            if (! is_array($result['data'] ?? null) || ! array_is_list($result['data']) || ! is_bool($result['has_more'] ?? null)) {
                throw new RuntimeException('Stripe returned an invalid invoice list.');
            }
            foreach ($result['data'] as $invoice) {
                $id = is_array($invoice) ? ($invoice['id'] ?? null) : null;
                $subscriptionId = is_array($invoice)
                    ? ($invoice['subscription'] ?? $invoice['parent']['subscription_details']['subscription'] ?? null) : null;
                if (! is_array($invoice) || ! is_string($id) || ! preg_match('/\Ain_[A-Za-z0-9]+\z/', $id)
                    || isset($seen[$id]) || ($invoice['customer'] ?? null) !== $customerId
                    || $subscriptionId !== $record->subscription->stripe_subscription_id
                    || ! is_string($invoice['status'] ?? null) || ! is_string($invoice['collection_method'] ?? null)
                    || ! is_int($invoice['amount_due'] ?? null) || $invoice['amount_due'] < 0
                    || ! is_string($invoice['currency'] ?? null) || ! preg_match('/\A[a-z]{3}\z/i', $invoice['currency'])) {
                    throw new RuntimeException('Stripe returned an invalid subscription invoice.');
                }
                $seen[$id] = true;
                $invoices[] = $invoice;
            }
            if (! $result['has_more']) {
                return $invoices;
            }
            $last = end($result['data']);
            if (! is_array($last) || ! is_string($last['id'] ?? null) || ! preg_match('/\Ain_[A-Za-z0-9]+\z/', $last['id'])) {
                throw new RuntimeException('Stripe returned an invalid invoice cursor.');
            }
            $startingAfter = $last['id'];
        }

        throw new RuntimeException('Stripe invoice reconciliation exceeded its page limit.');
    }

    /**
     * Persist the latest authoritative subscription invoice.
     *
     * @param  PortalSiteRequest  $record  Owning request.
     * @param  array<string, mixed>  $invoice  Stripe invoice.
     * @return void
     */
    private function saveInvoice(PortalSiteRequest $record, array $invoice): void
    {
        $url = is_string($invoice['hosted_invoice_url'] ?? null)
            ? app(Stripe::class)->hostedUrl($invoice['hosted_invoice_url'], 'invoice.stripe.com') : null;
        PortalBillingInvoice::updateOrCreate(['stripe_invoice_id' => $invoice['id']], [
            'portal_site_request_id' => $record->id, 'service_subscription_id' => $record->subscription->id,
            'stripe_subscription_id' => $record->subscription->stripe_subscription_id,
            'status' => $invoice['status'], 'collection_method' => $invoice['collection_method'],
            'due_at' => is_int($invoice['due_date'] ?? null) ? now()->setTimestamp($invoice['due_date']) : null,
            'amount_due' => $invoice['amount_due'], 'currency' => strtoupper($invoice['currency']),
            'hosted_invoice_url' => $url, 'stripe_event_created' => null,
        ]);
    }

    /**
     * Verify the subscription's customer, realm and immutable Aeris request ownership.
     *
     * @param  array<string, mixed>  $subscription  Stripe subscription.
     * @param  PortalSiteRequest  $record  Expected request.
     * @param  string  $customerId  Expected customer.
     * @param  bool  $isLive  Expected Stripe realm.
     * @return void
     */
    private function validateSubscription(array $subscription, PortalSiteRequest $record, string $customerId, bool $isLive): void
    {
        $metadata = $subscription['metadata'] ?? [];
        if (! is_array($metadata) || ($subscription['id'] ?? null) !== $record->subscription->stripe_subscription_id
            || ($subscription['customer'] ?? null) !== $customerId || ($subscription['livemode'] ?? null) !== $isLive
            || ! is_string($subscription['status'] ?? null)
            || (isset($metadata['aeris_subscription_id']) && $metadata['aeris_subscription_id'] !== (string) $record->subscription->id)
            || (isset($metadata['aeris_request_id']) && $metadata['aeris_request_id'] !== (string) $record->id)
            || (isset($metadata['aeris_organization_id']) && $metadata['aeris_organization_id'] !== (string) $record->organization_id)) {
            throw new RuntimeException('Stripe subscription ownership could not be confirmed.');
        }
    }

    /**
     * Record delinquency, cancellation timing and recovery from the latest Stripe state.
     *
     * @param  PortalSiteRequest  $snapshot  Request loaded before Stripe communication.
     * @param  array<string, mixed>  $subscription  Authoritative Stripe subscription.
     * @param  bool  $overdue  Whether an emailed invoice has passed its due date.
     * @param  string  $lease  Reconciliation lease token.
     * @return void
     */
    private function saveSubscriptionState(PortalSiteRequest $snapshot, array $subscription, bool $overdue, string $lease): void
    {
        DB::transaction(function () use ($snapshot, $subscription, $overdue, $lease): void {
            $record = PortalSiteRequest::whereKey($snapshot->id)->lockForUpdate()->firstOrFail();
            $billing = ServiceSubscription::whereKey($snapshot->subscription->id)->lockForUpdate()->firstOrFail();
            if ($record->billing_lease_token !== $lease || $billing->stripe_subscription_id !== $subscription['id']) {
                throw new RuntimeException('The billing reconciliation reservation changed.');
            }
            $status = $subscription['status'];
            $periodEnd = $subscription['current_period_end'] ?? $subscription['items']['data'][0]['current_period_end'] ?? null;
            if (($subscription['cancel_at_period_end'] ?? false) === true) {
                $billing->cancellation_requested_at ??= now();
                $effective = $subscription['cancel_at'] ?? $periodEnd;
                if (is_int($effective)) {
                    $billing->cancellation_effective_at = now()->setTimestamp($effective);
                    if ($record->billing_deletion_at === null) {
                        $record->billing_deletion_at = $billing->cancellation_effective_at->copy()->addDays($this->retentionDays());
                    }
                }
            }
            if (is_int($periodEnd)) {
                $billing->billing_period_end = now()->setTimestamp($periodEnd);
            }
            if ($billing->cancellation_requested_at !== null && $billing->cancellation_effective_at?->isPast()
                && $billing->billing_status !== 'payment_issue') {
                $billing->billing_status = 'cancelled';
                $deletionAt = $billing->cancellation_effective_at->copy()->addDays($this->retentionDays());
                if ($record->billing_deletion_at === null || $deletionAt->lt($record->billing_deletion_at)) {
                    $record->billing_deletion_at = $deletionAt;
                }
            }
            $billing->stripe_subscription_status = $status;
            if ($status === 'canceled' && $billing->cancellation_requested_at !== null) {
                $billing->billing_status = 'cancelled';
                $billing->cancellation_effective_at ??= now();
                $record->billing_deletion_at ??= now()->addDays($this->retentionDays());
            } elseif ($status === 'unpaid' || ($status === 'canceled' && $billing->cancellation_requested_at === null)
                || ($billing->paysByInvoice() && $overdue)) {
                app(ServiceSubscriptionSync::class)->markPaymentIssue($billing, $record);
            } elseif ($status === 'active' && ! $overdue && $billing->billing_status === 'payment_issue') {
                $billing->billing_status = 'active';
                $billing->billing_issue_at = null;
                $record->billing_deletion_at = null;
            } elseif ($billing->billing_status === 'setup_pending' || $billing->billing_status === 'setup_uncertain') {
                $billing->billing_status = 'active';
            }
            $billing->stripe_synced_at = now();
            $billing->saveOrFail();
            $record->billing_retry_at = null;
            $record->billing_recovery_note = null;
            $record->saveOrFail();
        });
    }

    /**
     * Resolve the bounded organization-configured retention period.
     *
     * @return int Retention in days.
     */
    private function retentionDays(): int
    {
        $days = app(CustomerSettings::class)->retentionDays();

        return is_numeric($days) && (int) $days >= 1 && (int) $days <= 365 ? (int) $days : 30;
    }
}
