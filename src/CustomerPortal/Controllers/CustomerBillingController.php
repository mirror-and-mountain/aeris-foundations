<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\Http\Controllers\Controller;
use RuntimeException;

class CustomerBillingController extends Controller
{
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
