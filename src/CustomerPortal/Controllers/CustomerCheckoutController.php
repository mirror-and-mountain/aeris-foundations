<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerCheckout;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use RuntimeException;

class CustomerCheckoutController extends Controller
{
    /**
     * Show the order form to an authorized organization owner.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View
     */
    public function create(Request $request, string $organization, CustomerAccess $access): View
    {
        $membership = $access->membership($request, $organization, true);
        $methods = app(CustomerSettings::class)->paymentMethods();
        abort_if($methods === [], 404);

        return view('aeris::customer.purchase', [
            'organization' => $membership->organization, 'membership' => $membership, 'paymentMethods' => $methods,
            'plans' => PortalPlan::whereIn('service_type', array_keys(app(Features::class)->serviceTypes()))->where('enabled', true)->whereNull('archived_at')->orderBy('name')->get()
                ->filter(fn (PortalPlan $plan): bool => $plan->orderableApplications() !== [])->values(),
            'environmentSizes' => EnvironmentSizes::current(),
        ]);
    }

    /**
     * Place an order only after an authoritative worker hold.
     *
     * Card orders continue to Stripe Checkout; invoice orders continue to administrator setup, or straight to provisioning for applications without an administrator.
     *
     * @param  Request  $request  Customer input.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerCheckout  $checkout  Durable checkout service.
     * @return RedirectResponse Stripe Checkout, administrator setup or a visible error.
     */
    public function store(Request $request, string $organization, CustomerAccess $access, CustomerCheckout $checkout): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $methods = app(CustomerSettings::class)->paymentMethods();
        abort_if($methods === [], 404);
        $input = $request->all();
        if (count($methods) === 1) {
            $input['payment_method'] ??= $methods[0];
        }
        unset($request['password'], $request['password_confirmation']);
        $data = validator($input, [
            'plan' => ['required', 'integer', 'min:1'], 'period' => ['required', 'in:monthly,yearly'],
            'application' => ['nullable', 'string', 'max:32'],
            'location' => ['nullable', 'integer', 'min:1'],
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'retry_of_purchase_id' => ['nullable', 'integer', 'min:1'],
            'retry_terms_token' => ['required_with:retry_of_purchase_id', 'nullable', 'string', 'size:64'],
            'payment_method' => ['required', 'string', Rule::in($methods)],
            'worker_connection_id' => ['prohibited'], 'size' => ['prohibited'],
        ])->validate();
        foreach (['title' => 160] as $field => $limit) {
            if (strlen($data[$field]) > $limit) {
                throw ValidationException::withMessages([$field => "This field must be at most $limit bytes."]);
            }
        }
        try {
            $purchase = $checkout->start($request, $organization, $data);
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['checkout' => Copy::text('pages.customer-portals.order-unavailable')]);
        }
        if ($purchase->state === 'awaiting_setup' && ! app(ApplicationRegistry::class)->requiresAdministrator($purchase->siteRequest->application)) {
            app(CustomerFulfillment::class)->completeSetup($purchase->id, [], fn () => $access->lockOwner($request, $organization));

            return $this->afterSetup($organization, $purchase);
        }
        if ($data['payment_method'] === 'invoice') {
            return redirect()->route('customer.checkout.setup', [$organization, $purchase->id]);
        }

        if ($purchase->state !== 'checkout' || ! $purchase->checkout_url) {
            return redirect()->route('customer.billing.show', $organization)
                ->with('status', 'Checkout status is being reconciled. Check the order before retrying.');
        }

        return redirect()->away($purchase->checkout_url);
    }

    /**
     * Show administrator setup for an owned, payment-confirmed card order or a held invoice order.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  string  $organization  Organization identifier.
     * @param  int  $purchase  Paid order identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View Administrator credential form.
     */
    public function setup(Request $request, string $organization, int $purchase, CustomerAccess $access): View
    {
        $membership = $access->membership($request, $organization, true);
        $order = PortalPurchase::where('organization_id', $organization)->with('siteRequest')->findOrFail($purchase);
        abort_unless($order->state === 'awaiting_setup'
            && ($order->payment_confirmed_at !== null || $order->siteRequest->paysByInvoice()), 409);

        return view('aeris::customer.setup', ['organization' => $membership->organization, 'purchase' => $order]);
    }

    /**
     * Accept credentials after payment and resume the existing fulfillment safeguards.
     *
     * @param  Request  $request  Administrator credentials, never flashed to the session.
     * @param  string  $organization  Organization identifier.
     * @param  int  $purchase  Paid order identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerFulfillment  $fulfillment  Leased provisioning service.
     * @return RedirectResponse Order progress or validation errors.
     */
    public function completeSetup(Request $request, string $organization, int $purchase, CustomerAccess $access, CustomerFulfillment $fulfillment): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $order = PortalPurchase::where('organization_id', $organization)->with('siteRequest')->findOrFail($purchase);
        $input = $request->all();
        unset($request['password'], $request['password_confirmation']);
        $data = validator($input, app(ApplicationRegistry::class)->administratorRules($order->siteRequest->application))->validate();
        foreach (['admin_user' => 60, 'admin_email' => 254, 'password' => 256] as $field => $limit) {
            if (isset($data[$field]) && strlen($data[$field]) > $limit) {
                throw ValidationException::withMessages([$field => "This field must be at most $limit bytes."]);
            }
        }
        $fulfillment->completeSetup($order->id, $data, fn () => $access->lockOwner($request, $organization));

        return $this->afterSetup($organization, $order);
    }

    /**
     * Redirect to billing with the outcome of order setup.
     *
     * @param  string  $organization  Organization identifier.
     * @param  PortalPurchase  $order  Order whose setup was just completed.
     * @return RedirectResponse Billing with a status or an expiry error.
     */
    private function afterSetup(string $organization, PortalPurchase $order): RedirectResponse
    {
        $state = $order->fresh()->state;
        if (in_array($state, ['release_pending', 'released'], true)) {
            return redirect()->route('customer.billing.show', $organization)
                ->withErrors(['checkout' => Copy::text('pages.customer-portals.order-setup-invoice-expired')]);
        }

        return redirect()->route('customer.billing.show', $organization)
            ->with('status', Copy::text($state === 'refund_required'
                ? ($order->siteRequest->paysByInvoice() ? 'pages.customer-portals.order-attention-invoice' : 'pages.customer-portals.order-attention')
                : 'pages.customer-portals.order-setup-saved'));
    }

    /**
     * Review current plan terms before starting a replacement checkout.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  string  $organization  Organization identifier.
     * @param  int  $purchase  Previous order attempt.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View
     */
    public function retry(Request $request, string $organization, int $purchase, CustomerAccess $access): View
    {
        $membership = $access->membership($request, $organization, true);
        $methods = app(CustomerSettings::class)->paymentMethods();
        abort_if($methods === [], 404);
        $retry = PortalPurchase::where('organization_id', $organization)->with('siteRequest')->findOrFail($purchase);
        abort_unless(in_array($retry->state, ['released', 'unavailable'], true) && ! $retry->hold_release_pending
            && $retry->siteRequest->site_id === null, 409);

        return view('aeris::customer.retry-checkout', [
            'organization' => $membership->organization, 'retry' => $retry,
            'plans' => PortalPlan::whereIn('service_type', array_keys(app(Features::class)->serviceTypes()))->where('enabled', true)->whereNull('archived_at')->orderBy('name')->get()
                ->filter(fn (PortalPlan $plan): bool => $plan->orderableApplications() !== [])->values(),
            'environmentSizes' => EnvironmentSizes::current(), 'paymentMethods' => $methods,
        ]);
    }

    /**
     * Reopen only an organization's own still-active hosted checkout.
     *
     * @param  Request  $request  Customer session.
     * @param  string  $organization  Organization identifier.
     * @param  int  $purchase  Order identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse
     */
    public function show(Request $request, string $organization, int $purchase, CustomerAccess $access): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $order = PortalPurchase::where('organization_id', $organization)->findOrFail($purchase);
        abort_unless($order->state === 'checkout' && $order->checkout_expires_at->isFuture() && $order->checkout_url, 409);

        return redirect()->away(app(Stripe::class)->hostedUrl($order->checkout_url, 'checkout.stripe.com'));
    }

    /**
     * Expire an owned checkout before releasing its worker hold.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  string  $organization  Organization identifier.
     * @param  int  $purchase  Order identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerFulfillment  $fulfillment  Durable cancellation service.
     * @return RedirectResponse Confirmed cancellation or explicit pending state.
     */
    public function cancel(Request $request, string $organization, int $purchase, CustomerAccess $access, CustomerFulfillment $fulfillment): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $order = PortalPurchase::where('organization_id', $organization)->findOrFail($purchase);
        abort_unless(in_array($order->state, ['checkout', 'checkout_uncertain', 'holding', 'release_pending', 'released', 'unavailable', 'cancelled'], true)
            || ($order->state === 'awaiting_setup' && $order->payment_confirmed_at === null), 409);
        $cancelled = $fulfillment->cancelOrder($order->id, fn () => $access->lockOwner($request, $organization));
        if (! $cancelled) {
            return back()->withErrors(['checkout' => 'Cancellation or capacity release could not be confirmed. Check this order before retrying.']);
        }

        return back()->with('status', 'Order cancelled and held capacity released.');
    }
}
