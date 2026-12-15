<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\ServiceOffer;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\CustomerRequestBilling;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class OperatorOrderController extends Controller
{
    /**
     * List customer orders and open service offers for authorized operators.
     *
     * @return View
     */
    public function orders(): View
    {
        return view('aeris::customer.operator-orders', ['orders' => PortalPurchase::with(['organization', 'siteRequest.subscription.plan'])
            ->where('state', '!=', 'superseded')->latest()->get(),
            'offers' => ServiceOffer::where('state', 'open')->with(['organization', 'plan', 'recipient'])->latest()->get()]);
    }

    /**
     * Show an order with its payment method and durable payment and provisioning status.
     *
     * @param  int  $purchase  Purchase identifier.
     * @return View
     */
    public function order(int $purchase): View
    {
        $order = PortalPurchase::with(['organization', 'siteRequest.subscription.plan'])->findOrFail($purchase);

        return view('aeris::customer.operator-order', ['siteRequest' => $order->siteRequest, 'order' => $order,
            'resumable' => app(CustomerFulfillment::class)->resumable($order)]);
    }

    /**
     * Resume a recovery order whose environments all exist on its worker.
     *
     * @param  Request  $request  Authenticated operator.
     * @param  int  $purchase  Purchase identifier.
     * @param  CustomerFulfillment  $fulfillment  Durable order fulfilment.
     * @return RedirectResponse
     */
    public function resumeOrder(Request $request, int $purchase, CustomerFulfillment $fulfillment): RedirectResponse
    {
        $state = $fulfillment->resumeOrder($purchase, function () use ($request): void {
            $operator = Models::user()::whereKey($request->user('web')->id)->lockForUpdate()->firstOrFail();
            abort_unless($operator->role === PortalRole::SuperAdmin, 403);
        });
        if ($state === 'refund_required') {
            return back()->withErrors(['order' => Copy::text('pages.customer-portals.operator-order-resume-failed')]);
        }

        return back()->with('status', Copy::text($state === 'ready' ? 'pages.customer-portals.operator-order-resumed' : 'pages.customer-portals.operator-order-resume-pending'));
    }

    /**
     * Queue another subscription setup attempt after Stripe rejected the previous one.
     *
     * @param  Request  $request  Authenticated operator.
     * @param  int  $purchase  Purchase identifier.
     * @param  CustomerRequestBilling  $billing  Invoice subscription setup.
     * @return RedirectResponse
     */
    public function retryBilling(Request $request, int $purchase, CustomerRequestBilling $billing): RedirectResponse
    {
        abort_unless($request->user('web')?->role === PortalRole::SuperAdmin, 403);
        $order = PortalPurchase::findOrFail($purchase);
        if (! $order->portal_site_request_id || ! $billing->retry($order->portal_site_request_id)) {
            return back()->withErrors(['billing' => Copy::text('pages.customer-portals.order-billing-retry-unavailable')]);
        }

        return back()->with('status', Copy::text('pages.customer-portals.order-billing-retry-queued'));
    }

    /**
     * Expire an unpaid order before releasing its capacity reservation.
     *
     * @param  Request  $request  Authenticated operator.
     * @param  int  $purchase  Purchase identifier.
     * @param  CustomerFulfillment  $fulfillment  Durable checkout cancellation.
     * @return RedirectResponse
     */
    public function cancelOrder(Request $request, int $purchase, CustomerFulfillment $fulfillment): RedirectResponse
    {
        $order = PortalPurchase::findOrFail($purchase);
        abort_unless(in_array($order->state, ['checkout', 'checkout_uncertain', 'holding', 'release_pending', 'released', 'unavailable', 'cancelled'], true)
            || ($order->state === 'awaiting_setup' && $order->payment_confirmed_at === null), 409);
        $cancelled = $fulfillment->cancelOrder($order->id, function () use ($request): void {
            $operator = Models::user()::whereKey($request->user('web')->id)->lockForUpdate()->firstOrFail();
            abort_unless($operator->role === PortalRole::SuperAdmin, 403);
        });
        if (! $cancelled) {
            return back()->withErrors(['checkout' => 'Cancellation or capacity release could not be confirmed. Check this order before retrying.']);
        }

        return back()->with('status', 'Order cancelled and held capacity released.');
    }
}
