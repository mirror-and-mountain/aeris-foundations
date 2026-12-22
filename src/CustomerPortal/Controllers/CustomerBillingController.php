<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\ServiceOffer;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerBillingCancellation;
use MM\Aeris\CustomerPortal\Services\CustomerFailureLog;
use MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use RuntimeException;

class CustomerBillingController extends Controller
{
    /**
     * List invoices across organizations where the current customer can access billing.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  Stripe  $stripe  Stripe API.
     * @return View
     */
    public function index(Request $request, Stripe $stripe): View
    {
        $memberships = PortalMembership::query()
            ->where('portal_user_id', $request->user('customer')->id)
            ->where('role', 'owner')
            ->whereIn('organization_id', app(CustomerMfaPolicy::class)->accessibleOrganizationIds($request))
            ->with('organization')
            ->get();
        $organizationIds = $memberships->pluck('organization_id');
        $accounts = PortalBillingAccount::query()->whereIn('organization_id', $organizationIds)
            ->get()->keyBy('organization_id');
        $invoices = [];
        $organizationErrors = [];

        foreach ($memberships as $membership) {
            $organization = $membership->organization;
            $account = $accounts->get($membership->organization_id);
            if (! $account) {
                continue;
            }

            try {
                $subscriptionIds = $this->subscriptionIdsForOrganization($membership->organization_id);
                $plans = $this->planNamesForOrganization($membership->organization_id);
                foreach ($this->allCustomerInvoices($stripe, $account->stripe_customer_id, $subscriptionIds) as $invoice) {
                    $invoice['plan'] = $plans[$invoice['subscription']] ?? null;
                    $invoice['organization'] = $organization->name;
                    $invoice['organization_id'] = $organization->id;
                    $invoices[] = $invoice;
                }
            } catch (RuntimeException) {
                $organizationErrors[] = ['organization' => $organization->name];
            }
        }

        usort($invoices, static fn (array $left, array $right): int => $right['created'] <=> $left['created']);
        $perPage = 25;
        $total = count($invoices);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = min(max(1, (int) $request->query('page', 1)), $lastPage);
        $pageInvoices = array_slice($invoices, ($currentPage - 1) * $perPage, $perPage);
        $paginator = new LengthAwarePaginator($pageInvoices, $total, $perPage, $currentPage, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'query' => $request->query(),
        ]);

        return view('aeris::customer.invoices', ['invoices' => $paginator, 'organizationErrors' => $organizationErrors]);
    }

    /**
     * Show the owner's orders, subscriptions and invoices.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  Stripe  $stripe  Stripe API.
     * @return View
     */
    public function show(Request $request, string $organization, CustomerAccess $access, Stripe $stripe): View
    {
        $member = $access->membership($request, $organization, true);
        $orderStatuses = [
            'selecting', 'holding', 'awaiting_payment', 'checkout_uncertain', 'unavailable',
            'release_pending', 'hold_release_pending', 'paid', 'awaiting_setup', 'provisioning', 'waiting_root',
            'submitted', 'ready', 'refund_required', 'cancelled',
        ];
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in(['all', ...$orderStatuses])],
        ]);
        $orderSearch = trim($filters['q'] ?? '');
        $orderStatus = $filters['status'] ?? 'all';
        $purchases = PortalPurchase::where('organization_id', $organization)->where('state', '!=', 'superseded')
            ->with('siteRequest')->latest()->get()->filter(function (PortalPurchase $purchase) use ($orderSearch, $orderStatus): bool {
                $state = in_array($purchase->state, ['checkout', 'released'], true) ? 'awaiting_payment' : $purchase->state;
                $site = $purchase->siteRequest;

                return ($orderStatus === 'all' || $state === $orderStatus)
                    && ($orderSearch === '' || collect([$site->title, $site->slug, $site->plan_snapshot['name']])
                        ->contains(fn (string $value) => Str::contains($value, $orderSearch, true)));
            });
        $account = PortalBillingAccount::where('organization_id', $organization)->first();
        $subscriptions = PortalSiteRequest::where('organization_id', $organization)
            ->where(function ($query): void {
                $query->whereHas('subscription', fn ($subscription) => $subscription->whereNotNull('stripe_subscription_id'))
                    ->orWhereHas('purchase', fn ($purchase) => $purchase->whereNotNull('stripe_subscription_id'));
            })->with('purchase', 'subscription.plan')->orderBy('id')->get()->map(fn (PortalSiteRequest $record): array => [
                'request_id' => $record->id, 'site_id' => $record->site_id, 'title' => $record->title,
                'plan' => $record->subscription?->plan?->name ?? $record->plan_snapshot['name'] ?? null,
                'subscription_id' => $record->subscription?->stripe_subscription_id ?? $record->purchase?->stripe_subscription_id,
                'status' => $record->subscription?->billing_status,
                'cancel_at' => $record->subscription?->cancellation_effective_at?->toDateString()
                    ?? Copy::text('pages.customer-portals.billing-pending-confirmation'),
                'cancellation_requested' => $record->subscription?->cancellation_requested_at !== null,
            ])->filter(fn (array $subscription): bool => $subscription['subscription_id'] !== null
                && $subscription['status'] !== 'cancelled')->values();
        $invoices = [];
        $error = null;
        $subscriptionIds = $this->subscriptionIdsForOrganization($organization);
        $plans = $this->planNamesForOrganization($organization);
        if ($account) {
            try {
                $result = $stripe->request('GET', '/invoices', ['customer' => $account->stripe_customer_id, 'limit' => 100], requireEnabled: false);
                if (! is_array($result['data'] ?? null) || ! array_is_list($result['data'])) {
                    throw new RuntimeException('Invalid invoice response.');
                }
                foreach ($result['data'] as $invoice) {
                    if (! is_array($invoice) || ($invoice['customer'] ?? null) !== $account->stripe_customer_id
                        || ! is_int($invoice['amount_due'] ?? null) || ! is_string($invoice['currency'] ?? null)) {
                        throw new RuntimeException('Invalid invoice response.');
                    }
                    if (! $this->belongsToOrganizationSubscription($invoice, $subscriptionIds)) {
                        continue;
                    }
                    $url = null;
                    if (is_string($invoice['hosted_invoice_url'] ?? null)) {
                        $url = $stripe->hostedUrl($invoice['hosted_invoice_url'], 'invoice.stripe.com');
                    }
                    $invoices[] = ['number' => $invoice['number'] ?? $invoice['id'] ?? 'Invoice',
                        'plan' => $plans[$this->invoiceSubscription($invoice)] ?? null,
                        'amount_due' => $invoice['amount_due'], 'currency' => strtoupper($invoice['currency']),
                        'status' => $invoice['status'] ?? 'unknown', 'overdue' => $this->isOverdue($invoice), 'url' => $url];
                }
            } catch (RuntimeException) {
                $error = 'Invoices could not be loaded. Try again later.';
                $invoices = [];
            }
        }

        return view('aeris::customer.billing', ['organization' => $member->organization, 'membership' => $member, 'account' => $account,
            'sites' => $access->sites($member)->get(),
            'offers' => ServiceOffer::where('organization_id', $organization)->where('state', 'open')->with('plan')->latest()->get(),
            'purchases' => $purchases, 'orderSearch' => $orderSearch, 'orderStatus' => $orderStatus, 'orderStatuses' => $orderStatuses,
            'paymentMethods' => app(CustomerSettings::class)->paymentMethods(),
            'invoices' => $invoices, 'subscriptions' => $subscriptions, 'error' => $error,
            'sharedCustomer' => $account !== null && PortalBillingAccount::where('stripe_customer_id', $account->stripe_customer_id)
                ->where('organization_id', '!=', $organization)->exists()]);
    }

    /**
     * Schedule cancellation at the end of the current billing period.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  string  $organization  Organization identifier.
     * @param  int  $siteRequest  Site request identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerBillingCancellation  $cancellation  Stripe cancellation service.
     * @return RedirectResponse
     */
    public function cancel(Request $request, string $organization, int $siteRequest, CustomerAccess $access,
        CustomerBillingCancellation $cancellation): RedirectResponse
    {
        $access->membership($request, $organization, true);
        try {
            $cancellation->cancelAtPeriodEnd($organization, $siteRequest);
        } catch (RuntimeException $exception) {
            CustomerFailureLog::record('billing.cancel', $exception);

            return back()->withErrors(['billing' => Copy::text('pages.customer-portals.billing-cancel-failed')]);
        }

        return back()->with('status', Copy::text('pages.customer-portals.billing-cancel-scheduled'));
    }

    /**
     * Retrieve every invoice for one Stripe customer, following provider pagination.
     *
     * @param  Stripe  $stripe  Stripe API.
     * @param  string  $customer  Organization's Stripe customer ID.
     * @param  array<int, string>  $subscriptionIds  This organization's subscriptions.
     * @return array<int, array<string, mixed>>
     */
    private function allCustomerInvoices(Stripe $stripe, string $customer, array $subscriptionIds): array
    {
        $invoices = [];
        $seen = [];
        $startingAfter = null;

        do {
            $parameters = ['customer' => $customer, 'limit' => 100];
            if ($startingAfter !== null) {
                $parameters['starting_after'] = $startingAfter;
            }
            $result = $stripe->request('GET', '/invoices', $parameters, requireEnabled: false);
            if (! is_array($result['data'] ?? null) || ! array_is_list($result['data']) || ! is_bool($result['has_more'] ?? null)) {
                throw new RuntimeException('Invalid invoice response.');
            }

            $pageLastId = null;
            foreach ($result['data'] as $invoice) {
                if (! is_array($invoice) || ! is_string($invoice['id'] ?? null) || $invoice['id'] === ''
                    || isset($seen[$invoice['id']]) || ($invoice['customer'] ?? null) !== $customer
                    || ! is_int($invoice['amount_due'] ?? null) || ! is_string($invoice['currency'] ?? null)) {
                    throw new RuntimeException('Invalid invoice response.');
                }
                if (! $this->belongsToOrganizationSubscription($invoice, $subscriptionIds)) {
                    continue;
                }
                $seen[$invoice['id']] = true;
                $pageLastId = $invoice['id'];
                $url = null;
                if (is_string($invoice['hosted_invoice_url'] ?? null)) {
                    $url = $stripe->hostedUrl($invoice['hosted_invoice_url'], 'invoice.stripe.com');
                }
                $invoices[] = [
                    'number' => is_string($invoice['number'] ?? null) ? $invoice['number'] : $invoice['id'],
                    'amount_due' => $invoice['amount_due'],
                    'currency' => strtoupper($invoice['currency']),
                    'status' => is_string($invoice['status'] ?? null) ? $invoice['status'] : 'unknown',
                    'overdue' => $this->isOverdue($invoice),
                    'url' => $url,
                    'created' => is_int($invoice['created'] ?? null) ? $invoice['created'] : 0,
                    'subscription' => $this->invoiceSubscription($invoice),
                ];
            }

            if ($result['has_more'] && $pageLastId === null) {
                throw new RuntimeException('Invalid invoice response.');
            }
            $startingAfter = $pageLastId;
        } while ($result['has_more']);

        return $invoices;
    }

    /**
     * Resolve subscriptions purchased or requested by one organization only.
     *
     * @param  string  $organizationId  Organization identifier.
     * @return array<int, string>
     */
    private function subscriptionIdsForOrganization(string $organizationId): array
    {
        return ServiceSubscription::where('organization_id', $organizationId)->whereNotNull('stripe_subscription_id')
            ->pluck('stripe_subscription_id')->merge(
                PortalPurchase::where('organization_id', $organizationId)->whereNotNull('stripe_subscription_id')
                    ->pluck('stripe_subscription_id')
            )->unique()->values()->all();
    }

    /**
     * Map one organization's Stripe subscription IDs to the names of the plans they were ordered on.
     *
     * @param  string  $organizationId  Organization identifier.
     * @return array<string, string>
     */
    private function planNamesForOrganization(string $organizationId): array
    {
        return ServiceSubscription::where('organization_id', $organizationId)->whereNotNull('stripe_subscription_id')
            ->with('plan')->get()->mapWithKeys(fn (ServiceSubscription $subscription): array => [
                $subscription->stripe_subscription_id => $subscription->plan->name,
            ])->all();
    }

    /**
     * Read the owning subscription from current and legacy Stripe invoice shapes.
     *
     * @param  array<string, mixed>  $invoice  Stripe invoice.
     * @return string Subscription ID, or an empty string when absent.
     */
    private function invoiceSubscription(array $invoice): string
    {
        $subscription = $invoice['subscription'] ?? $invoice['parent']['subscription_details']['subscription'] ?? null;

        return is_string($subscription) ? $subscription : '';
    }

    /**
     * Filter shared-customer Stripe invoices using their owning subscription.
     *
     * @param  array<string, mixed>  $invoice  Stripe invoice.
     * @param  array<int, string>  $subscriptionIds  Organization-owned subscriptions.
     * @return bool Whether the invoice belongs to this organization.
     */
    private function belongsToOrganizationSubscription(array $invoice, array $subscriptionIds): bool
    {
        $subscription = $invoice['subscription'] ?? $invoice['parent']['subscription_details']['subscription'] ?? null;

        return is_string($subscription) && in_array($subscription, $subscriptionIds, true);
    }

    /**
     * Identify an unpaid, emailed invoice whose Stripe due date has passed.
     *
     * @param  array<string, mixed>  $invoice  Stripe invoice.
     * @return bool Whether the invoice is overdue.
     */
    private function isOverdue(array $invoice): bool
    {
        return ($invoice['status'] ?? null) === 'open'
            && ($invoice['collection_method'] ?? null) === 'send_invoice'
            && is_int($invoice['due_date'] ?? null)
            && $invoice['due_date'] < now()->timestamp;
    }

    /**
     * Open Stripe's organization-owned payment-method and subscription portal.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  Stripe  $stripe  Stripe API.
     * @return RedirectResponse
     */
    public function portal(Request $request, string $organization, CustomerAccess $access, Stripe $stripe): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $account = PortalBillingAccount::where('organization_id', $organization)->firstOrFail();
        if (PortalBillingAccount::where('stripe_customer_id', $account->stripe_customer_id)
            ->where('organization_id', '!=', $organization)->exists()) {
            return back()->withErrors(['billing' => 'This Stripe customer is shared by multiple organizations. Use the invoice links for this organization; the shared Stripe portal is unavailable to prevent access to other organizations’ billing.']);
        }
        try {
            $session = $stripe->request('POST', '/billing_portal/sessions', ['customer' => $account->stripe_customer_id,
                'return_url' => route('customer.billing.show', $organization)], requireEnabled: false);
            $url = $stripe->hostedUrl($session['url'] ?? null, 'billing.stripe.com');
        } catch (RuntimeException) {
            return back()->withErrors(['billing' => 'The billing portal could not be opened. Try again later.']);
        }

        return redirect()->away($url);
    }
}
