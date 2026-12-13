<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerCheckout;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\Http\Controllers\Controller;
use RuntimeException;

class CustomerCheckoutController extends Controller
{
    /**
     * Begin a subscription checkout only after an authoritative worker hold.
     *
     * @param  Request  $request  Customer input.
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerCheckout  $checkout  Durable checkout service.
     * @return RedirectResponse Stripe Checkout or a visible error.
     */
    public function store(Request $request, int $organization, CustomerAccess $access, CustomerCheckout $checkout): RedirectResponse
    {
        $access->membership($request, $organization, true);
        abort_unless(app(CustomerSettings::class)->values()['plan_mode'] === 'purchase', 404);
        $input = $request->all();
        unset($request['password'], $request['password_confirmation']);
        $data = validator($input, [
            'plan' => ['required', 'integer', 'min:1'], 'period' => ['required', 'in:monthly,yearly'],
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
            'worker_connection_id' => ['prohibited'], 'size' => ['prohibited'],
        ])->validate();
        foreach (['title' => 160, 'admin_user' => 60, 'admin_email' => 254, 'password' => 256] as $field => $limit) {
            if (strlen($data[$field]) > $limit) {
                throw ValidationException::withMessages([$field => "This field must be at most $limit bytes."]);
            }
        }
        try {
            $purchase = $checkout->start($request, $organization, $data);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['checkout' => 'Purchase checkout is not available at the moment.']);
        }

        if ($purchase->state !== 'checkout' || ! $purchase->checkout_url) {
            return redirect()->route('customer.organizations.show', $organization)
                ->with('status', 'Checkout status is being reconciled. Check the order before retrying.');
        }

        return redirect()->away($purchase->checkout_url);
    }

    /**
     * Reopen only an organization's own still-active hosted checkout.
     *
     * @param  Request  $request  Customer session.
     * @param  int  $organization  Organization identifier.
     * @param  int  $purchase  Order identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse
     */
    public function show(Request $request, int $organization, int $purchase, CustomerAccess $access): RedirectResponse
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
     * @param  int  $organization  Organization identifier.
     * @param  int  $purchase  Order identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerFulfillment  $fulfillment  Durable cancellation service.
     * @return RedirectResponse Confirmed cancellation or explicit pending state.
     */
    public function cancel(Request $request, int $organization, int $purchase, CustomerAccess $access, CustomerFulfillment $fulfillment): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $order = PortalPurchase::where('organization_id', $organization)->findOrFail($purchase);
        abort_unless(in_array($order->state, ['checkout', 'checkout_uncertain', 'holding', 'release_pending', 'released'], true), 409);
        $fulfillment->advance($order->id, true);
        if ($order->fresh()->state !== 'released') {
            return back()->withErrors(['checkout' => 'Cancellation or capacity release could not be confirmed. Check this order before retrying.']);
        }

        return back()->with('status', 'Checkout cancelled and held capacity released.');
    }
}
