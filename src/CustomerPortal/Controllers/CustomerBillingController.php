<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\Http\Controllers\Controller;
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
                foreach ($this->allCustomerInvoices($stripe, $account->stripe_customer_id) as $invoice) {
                    $invoice['organization'] = $organization->name;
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
     * List only invoices belonging to the owner's organization.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  Stripe  $stripe  Stripe API.
     * @return View
     */
    public function show(Request $request, int $organization, CustomerAccess $access, Stripe $stripe): View
    {
        $member = $access->membership($request, $organization, true);
        $account = PortalBillingAccount::where('organization_id', $organization)->first();
        $invoices = [];
        $error = null;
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
                    $url = null;
                    if (is_string($invoice['hosted_invoice_url'] ?? null)) {
                        $url = $stripe->hostedUrl($invoice['hosted_invoice_url'], 'invoice.stripe.com');
                    }
                    $invoices[] = ['number' => $invoice['number'] ?? $invoice['id'] ?? 'Invoice',
                        'amount_due' => $invoice['amount_due'], 'currency' => strtoupper($invoice['currency']),
                        'status' => $invoice['status'] ?? 'unknown', 'url' => $url];
                }
            } catch (RuntimeException) {
                $error = 'Invoices could not be loaded. Try again later.';
                $invoices = [];
            }
        }

        return view('aeris::customer.billing', ['organization' => $member->organization, 'account' => $account,
            'invoices' => $invoices, 'error' => $error]);
    }

    /**
     * Retrieve every invoice for one Stripe customer, following provider pagination.
     *
     * @param  Stripe  $stripe  Stripe API.
     * @param  string  $customer  Organization's Stripe customer ID.
     * @return array<int, array<string, mixed>>
     */
    private function allCustomerInvoices(Stripe $stripe, string $customer): array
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
                    'url' => $url,
                    'created' => is_int($invoice['created'] ?? null) ? $invoice['created'] : 0,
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
     * Open Stripe's organization-owned payment-method and subscription portal.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  Stripe  $stripe  Stripe API.
     * @return RedirectResponse
     */
    public function portal(Request $request, int $organization, CustomerAccess $access, Stripe $stripe): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $account = PortalBillingAccount::where('organization_id', $organization)->firstOrFail();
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
