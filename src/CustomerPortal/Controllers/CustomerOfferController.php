<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\ServiceOffer;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerCheckout;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use RuntimeException;

class CustomerOfferController extends Controller
{
    /**
     * Show an operator's service offer with the plan's current terms to an organization owner.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  string  $organization  Organization identifier.
     * @param  int  $offer  Offer identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View
     */
    public function show(Request $request, string $organization, int $offer, CustomerAccess $access): View
    {
        $membership = $access->membership($request, $organization, true);
        $record = ServiceOffer::where('organization_id', $organization)->with('plan')->findOrFail($offer);

        return view('aeris::customer.offer', [
            'organization' => $membership->organization, 'membership' => $membership, 'offer' => $record,
            'payable' => in_array('subscription', app(CustomerSettings::class)->paymentMethods(), true),
            'environmentSizes' => EnvironmentSizes::current(),
        ]);
    }

    /**
     * Accept an open offer and continue to Stripe Checkout with the offer's locked plan, period and site details.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  string  $organization  Organization identifier.
     * @param  int  $offer  Offer identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerCheckout  $checkout  Durable checkout service.
     * @return RedirectResponse Stripe Checkout or the offer with an error.
     */
    public function accept(Request $request, string $organization, int $offer, CustomerAccess $access, CustomerCheckout $checkout): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $record = ServiceOffer::where('organization_id', $organization)->where('state', 'open')->findOrFail($offer);
        if (! in_array('subscription', app(CustomerSettings::class)->paymentMethods(), true)) {
            throw ValidationException::withMessages(['offer' => Copy::text('pages.customer-portals.offer-unpayable')]);
        }
        if ($request->user('customer')->email_verified_at === null) {
            throw ValidationException::withMessages(['offer' => Copy::text('pages.customer-portals.offer-unverified')]);
        }
        $slug = (string) ($record->details['slug'] ?? '');
        $after = (int) PortalPurchase::max('id');
        try {
            $purchase = $checkout->place($organization, $request->user('customer'), function () use ($request, $organization, $record): void {
                $access = app(CustomerAccess::class);
                $access->lockOwner($request, $organization);
                ServiceOffer::whereKey($record->id)->where('state', 'open')->lockForUpdate()->firstOrFail();
            }, ['plan' => $record->portal_plan_id, 'period' => $record->period, 'location' => $record->details['location'] ?? $request->input('location'),
                'application' => $record->details['application'] ?? $request->input('application'), 'slug' => $slug,
                'title' => (string) ($record->details['title'] ?? ''), 'payment_method' => 'subscription']);
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (RuntimeException|ValidationException $exception) {
            $this->link($record, $organization, $slug, $after);
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            throw ValidationException::withMessages(['offer' => Copy::text('pages.customer-portals.order-unavailable')]);
        }
        $this->link($record, $organization, $slug, $after, $purchase);
        if ($purchase->state !== 'checkout' || ! $purchase->checkout_url) {
            return redirect()->route('customer.billing.show', $organization)
                ->with('status', 'Checkout status is being reconciled. Check the order before retrying.');
        }

        return redirect()->away($purchase->checkout_url);
    }

    /**
     * Mark an offer accepted once an order holds its slug, so a failed hold leaves the offer open to retry.
     *
     * @param  ServiceOffer  $offer  Offer being accepted.
     * @param  string  $organization  Organization identifier.
     * @param  string  $slug  Offered site slug.
     * @param  int  $after  Highest order identifier before this acceptance, so earlier orders are never linked.
     * @param  PortalPurchase|null  $purchase  Order created by the checkout, when it returned.
     * @return void
     */
    private function link(ServiceOffer $offer, string $organization, string $slug, int $after, ?PortalPurchase $purchase = null): void
    {
        $purchase ??= PortalPurchase::where('organization_id', $organization)->where('reserved_slug', $slug)
            ->where('id', '>', $after)->latest('id')->first();
        if ($purchase !== null && $purchase->reserved_slug === $slug) {
            ServiceOffer::whereKey($offer->id)->where('state', 'open')
                ->update(['state' => 'accepted', 'portal_purchase_id' => $purchase->id]);
        }
    }
}
