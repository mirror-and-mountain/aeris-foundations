<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use RuntimeException;
use Throwable;

class CustomerRequestBilling
{
    /**
     * Reconcile invoice-paid order subscriptions that still need to be created or confirmed.
     *
     * @return void
     */
    public function runPending(): void
    {
        PortalSiteRequest::query()->whereNotNull('site_id')->whereIn('billing_status', ['setup_pending', 'setup_uncertain'])
            ->where('payment_method', 'invoice')->where(fn (Builder $query) => $query->whereNull('billing_retry_at')->orWhere('billing_retry_at', '<=', now()))
            ->orderBy('id')->chunkById(50, function ($requests): void {
                foreach ($requests as $request) {
                    $this->ensureSubscription($request->id);
                }
            });
    }

    /**
     * Ensure that one provisioned invoice order has exactly one Stripe subscription.
     *
     * @param  int  $requestId  Request identifier.
     * @return void
     */
    public function ensureSubscription(int $requestId): void
    {
        $lease = (string) Str::uuid();
        $request = DB::transaction(function () use ($requestId, $lease): ?PortalSiteRequest {
            $record = PortalSiteRequest::whereKey($requestId)->lockForUpdate()->first();
            if (! $record || $record->site_id === null || ! in_array($record->billing_status, ['setup_pending', 'setup_uncertain'], true)
                || ! $record->paysByInvoice() || ($record->billing_lease_expires_at?->isFuture() ?? false)) {
                return null;
            }
            if ($record->invoice_due_days === null) {
                $days = app(CustomerSettings::class)->values()['invoice_due_days'] ?? 14;
                $record->invoice_due_days = is_numeric($days) && (int) $days >= 1 && (int) $days <= 90 ? (int) $days : 14;
            }
            $record->billing_lease_token = $lease;
            $record->billing_lease_expires_at = now()->addMinutes(2);
            $record->billing_operation_started_at ??= now();
            $record->billing_recovery_note = null;
            $record->saveOrFail();

            return $record->load('organization');
        });
        if (! $request) {
            return;
        }

        try {
            $this->createOrRecoverSubscription($request);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($request, $lease): void {
                $record = PortalSiteRequest::whereKey($request->id)->lockForUpdate()->first();
                if ($record && $record->billing_lease_token === $lease) {
                    $record->update(['billing_status' => 'setup_uncertain', 'billing_retry_at' => now()->addMinutes(5),
                        'billing_recovery_note' => 'Stripe subscription setup needs reconciliation.']);
                }
            });
            CustomerFailureLog::record('request-billing.subscription', $exception);
        } finally {
            PortalSiteRequest::whereKey($request->id)->where('billing_lease_token', $lease)
                ->update(['billing_lease_token' => null, 'billing_lease_expires_at' => null]);
        }
    }

    /**
     * Find a prior unknown Stripe outcome or create the recurring emailed-invoice subscription.
     *
     * @param  PortalSiteRequest  $request  Locked request snapshot.
     * @return void
     */
    private function createOrRecoverSubscription(PortalSiteRequest $request): void
    {
        $owner = PortalUser::whereKey($request->portal_user_id)->firstOrFail();
        $account = app(StripeCustomerForOrganization::class)->resolve($request->organization_id, $owner);
        $stripe = app(Stripe::class);
        $credentials = $stripe->credentials();
        $isLive = str_starts_with($credentials['secret_key'], 'sk_live_');
        $matches = $this->findSubscriptions($stripe, $account->stripe_customer_id, $request, $isLive);
        if (count($matches) > 1) {
            throw new RuntimeException('Multiple Stripe subscriptions match this request.');
        }
        if ($matches !== []) {
            $subscription = $matches[0];
            if ($request->stripe_subscription_id !== null && $request->stripe_subscription_id !== $subscription['id']) {
                throw new RuntimeException('Stripe subscription ownership does not match the recorded request.');
            }
        } else {
            if ($request->stripe_subscription_id !== null) {
                $subscription = $stripe->request('GET', '/subscriptions/'.$request->stripe_subscription_id);
            } else {
                $subscription = $stripe->request('POST', '/subscriptions', $this->subscriptionPayload($request, $account->stripe_customer_id),
                    'aeris-request-subscription-'.$request->id);
            }
        }
        $this->validateSubscription($subscription, $request, $account->stripe_customer_id, $isLive);
        $item = $subscription['items']['data'][0] ?? [];
        $periodEnd = $item['current_period_end'] ?? $subscription['current_period_end'] ?? null;
        DB::transaction(function () use ($request, $subscription, $periodEnd): void {
            $record = PortalSiteRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($record->stripe_subscription_id !== null && $record->stripe_subscription_id !== $subscription['id']) {
                throw new RuntimeException('A different Stripe subscription is already recorded.');
            }
            $record->update(['stripe_subscription_id' => $subscription['id'],
                'stripe_subscription_status' => $subscription['status'],
                'billing_status' => in_array($subscription['status'], ['active', 'past_due'], true) ? 'active' : 'payment_issue',
                'billing_period_end' => is_int($periodEnd) ? now()->setTimestamp($periodEnd) : null,
                'billing_retry_at' => null, 'billing_recovery_note' => null]);
        });
    }

    /**
     * Find all subscriptions carrying this exact Aeris request identity.
     *
     * @param  Stripe  $stripe  Stripe API client.
     * @param  string  $customerId  Linked Stripe customer.
     * @param  int  $requestId  Request identifier.
     * @param  bool  $isLive  Expected Stripe realm.
     * @return array<int, array<string, mixed>>
     */
    private function findSubscriptions(Stripe $stripe, string $customerId, PortalSiteRequest $request, bool $isLive): array
    {
        $matches = [];
        $startingAfter = null;
        for ($page = 0; $page < 100; $page++) {
            $query = ['customer' => $customerId, 'status' => 'all', 'limit' => 100];
            if ($startingAfter !== null) {
                $query['starting_after'] = $startingAfter;
            }
            $response = $stripe->request('GET', '/subscriptions', $query);
            if (! is_array($response['data'] ?? null) || ! is_bool($response['has_more'] ?? null)) {
                throw new RuntimeException('Stripe returned an invalid subscription list.');
            }
            foreach ($response['data'] as $subscription) {
                if (! is_array($subscription)) {
                    throw new RuntimeException('Stripe returned an invalid subscription record.');
                }
                if (($subscription['metadata']['aeris_request_id'] ?? null) === (string) $request->id) {
                    $this->validateSubscriptionIdentity($subscription, $customerId, $request, $isLive);
                    $matches[] = $subscription;
                }
            }
            if (! $response['has_more']) {
                return $matches;
            }
            $last = end($response['data']);
            if (! is_array($last) || ! is_string($last['id'] ?? null) || ! preg_match('/\Asub_[A-Za-z0-9]+\z/', $last['id'])) {
                throw new RuntimeException('Stripe returned an invalid subscription cursor.');
            }
            $startingAfter = $last['id'];
        }

        throw new RuntimeException('Stripe subscription reconciliation exceeded its page limit.');
    }

    /**
     * Build the recurring emailed-invoice subscription from the immutable request terms.
     *
     * @param  PortalSiteRequest  $request  Request snapshot.
     * @param  string  $customerId  Verified linked customer.
     * @return array<string, mixed>
     */
    private function subscriptionPayload(PortalSiteRequest $request, string $customerId): array
    {
        $terms = $request->plan_snapshot;
        $price = $terms['price'] ?? null;
        $currency = $terms['currency'] ?? null;
        $period = $terms['period'] ?? null;
        if (! is_int($price) || $price < 1 || ! is_string($currency) || ! preg_match('/\A[A-Z]{3}\z/', $currency)
            || ! in_array($period, ['monthly', 'yearly'], true) || ! is_int($request->invoice_due_days)
            || $request->invoice_due_days < 1 || $request->invoice_due_days > 90) {
            throw new RuntimeException('The recorded request billing terms are invalid.');
        }
        $organization = $request->organization;
        $name = mb_substr($organization->name.' — '.$request->title, 0, 250);
        $environmentNames = is_array($terms['environments'] ?? null) ? implode(', ', array_keys($terms['environments'])) : '';
        $description = mb_substr('Aeris site subscription for '.$organization->name.'; environments: '.$environmentNames, 0, 500);
        $metadata = ['aeris_request_id' => (string) $request->id,
            'aeris_organization_id' => (string) $request->organization_id,
            'aeris_site_id' => (string) $request->site_id];

        return ['customer' => $customerId, 'collection_method' => 'send_invoice', 'days_until_due' => $request->invoice_due_days,
            'items' => [['price_data' => ['currency' => strtolower($currency), 'unit_amount' => $price,
                'recurring' => ['interval' => $period === 'monthly' ? 'month' : 'year'],
                'product_data' => ['name' => $name, 'description' => $description, 'metadata' => $metadata]]]],
            'metadata' => $metadata];
    }

    /**
     * Check the retrieved or created subscription belongs to this request and Stripe realm.
     *
     * @param  array<string, mixed>  $subscription  Stripe subscription.
     * @param  PortalSiteRequest  $request  Expected request.
     * @param  string  $customerId  Expected customer.
     * @param  bool  $isLive  Expected Stripe realm.
     * @return void
     */
    private function validateSubscription(array $subscription, PortalSiteRequest $request, string $customerId, bool $isLive): void
    {
        $this->validateSubscriptionIdentity($subscription, $customerId, $request, $isLive);
        $terms = $request->plan_snapshot;
        $period = $terms['period'] ?? null;
        if (! in_array($period, ['monthly', 'yearly'], true)
            || ! is_int($terms['price'] ?? null) || ! is_string($terms['currency'] ?? null)) {
            throw new RuntimeException('The recorded request billing terms are invalid.');
        }
        $interval = $period === 'yearly' ? 'year' : 'month';
        $item = $subscription['items']['data'][0] ?? [];
        if (($subscription['collection_method'] ?? null) !== 'send_invoice'
            || ($subscription['days_until_due'] ?? null) !== $request->invoice_due_days
            || ! in_array($subscription['status'] ?? null, ['active', 'past_due'], true)
            || ($item['price']['recurring']['interval'] ?? null) !== $interval
            || ($item['price']['unit_amount'] ?? null) !== $terms['price']
            || ($item['price']['currency'] ?? null) !== strtolower($terms['currency'])) {
            throw new RuntimeException('Stripe subscription terms do not match the recorded request.');
        }
    }

    /**
     * Validate Stripe ID, request metadata, customer, and live/test mode.
     *
     * @param  array<string, mixed>  $subscription  Stripe subscription.
     * @param  string  $customerId  Expected customer.
     * @param  int  $requestId  Expected request.
     * @param  bool  $isLive  Expected Stripe realm.
     * @return void
     */
    private function validateSubscriptionIdentity(array $subscription, string $customerId, PortalSiteRequest $request, bool $isLive): void
    {
        $metadata = $subscription['metadata'] ?? [];
        if (! is_string($subscription['id'] ?? null) || ! preg_match('/\Asub_[A-Za-z0-9]+\z/', $subscription['id'])
            || ($subscription['customer'] ?? null) !== $customerId
            || ($metadata['aeris_request_id'] ?? null) !== (string) $request->id
            || ($metadata['aeris_organization_id'] ?? null) !== (string) $request->organization_id
            || ($metadata['aeris_site_id'] ?? null) !== (string) $request->site_id
            || ($subscription['livemode'] ?? null) !== $isLive) {
            throw new RuntimeException('Stripe subscription ownership could not be confirmed.');
        }
    }
}
