<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Models\ServiceOffer;
use MM\Aeris\CustomerPortal\Services\CustomerCheckout;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\CustomerPortal\ServiceTypes\WordPressHosting;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use RuntimeException;

class OperatorWordPressHostingController extends Controller
{
    /**
     * Show the form that provisions WordPress Hosting for a customer organization on one of its plans.
     *
     * @param  Request  $request  Operator request, optionally preselecting an organization.
     * @return View
     */
    public function create(Request $request): View
    {
        abort_unless(isset(app(Features::class)->serviceTypes()[WordPressHosting::ID]), 404);

        return view('aeris::customer.operator-provision-wordpress-hosting', [
            'organizations' => Models::organization()::query()->orderBy('name')->get(),
            'selectedOrganization' => $request->query('organization'),
            'plans' => $this->plans()->get(),
            'billingMethods' => $this->billingMethods(),
            'environmentSizes' => EnvironmentSizes::current(),
        ]);
    }

    /**
     * Provision WordPress Hosting for a customer and bill via a Stripe-hosted invoice.
     *
     * Operator orders start provisioning with the supplied administrator credentials.
     * Stripe emails a payment link when the invoice is issued after setup.
     *
     * @param  Request  $request  Operator input; credentials are never flashed to the session.
     * @param  CustomerCheckout  $checkout  Capacity hold and order placement.
     * @param  CustomerFulfillment  $fulfillment  Leased provisioning service.
     * @return RedirectResponse Order page, orders list or validation errors.
     */
    public function store(Request $request, CustomerCheckout $checkout, CustomerFulfillment $fulfillment): RedirectResponse
    {
        abort_unless(isset(app(Features::class)->serviceTypes()[WordPressHosting::ID]), 404);
        $input = $request->all();
        unset($request['password'], $request['password_confirmation']);
        $data = validator($input, [
            'organization' => ['required', 'ulid'],
            'plan' => ['required', 'integer', 'min:1'],
            'period' => ['required', 'in:monthly,yearly'],
            'location' => ['nullable', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'billing' => ['required', 'string', Rule::in(array_keys($this->billingMethods()))],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
        ])->validate();
        foreach (['title' => 160, 'admin_user' => 60, 'admin_email' => 254, 'password' => 256] as $field => $limit) {
            if (isset($data[$field]) && strlen($data[$field]) > $limit) {
                throw ValidationException::withMessages([$field => "This field must be at most $limit bytes."]);
            }
        }
        $organization = Models::organization()::query()->findOrFail($data['organization']);
        $plan = $this->plans()->find($data['plan']) ?? throw ValidationException::withMessages(['plan' => Copy::text('pages.customer-portals.provision-plan-unavailable')]);
        $owner = $this->owner($organization->id);
        if ($owner === null) {
            throw ValidationException::withMessages(['organization' => Copy::text('pages.customer-portals.provision-owner-required')]);
        }
        if ($owner->email_verified_at === null) {
            throw ValidationException::withMessages(['organization' => Copy::text('pages.customer-portals.provision-owner-unverified')]);
        }
        try {
            $purchase = $checkout->place($organization->id, $owner,
                fn () => Models::organization()::query()->lockForUpdate()->findOrFail($organization->id),
                ['plan' => $plan->id, 'period' => $data['period'], 'location' => $data['location'] ?? null, 'slug' => $data['slug'], 'title' => $data['title'],
                    'payment_method' => 'invoice']);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['checkout' => Copy::text('pages.customer-portals.order-unavailable')]);
        }
        $fulfillment->completeSetup($purchase->id, ['admin_user' => $data['admin_user'], 'admin_email' => $data['admin_email'],
            'password' => $data['password']], fn () => null);

        return redirect()->route('customer-orders.show', $purchase->id)
            ->with('status', Copy::text('pages.customer-portals.provision-started'));
    }

    /**
     * Cancel an open checkout-link offer before the owner accepts it.
     *
     * @param  int  $offer  Offer identifier.
     * @return RedirectResponse
     */
    public function cancelOffer(int $offer): RedirectResponse
    {
        $record = ServiceOffer::findOrFail($offer);
        $cancelled = ServiceOffer::whereKey($record->id)->where('state', 'open')->update(['state' => 'cancelled']);

        return back()->with('status', Copy::text($cancelled ? 'pages.customer-portals.offer-cancelled' : 'pages.customer-portals.offer-not-open'));
    }

    /**
     * Find the organization owner who receives checkout links and Stripe invoices.
     *
     * @param  string  $organization  Organization identifier.
     * @return PortalUser|null The earliest owner, or null when the organization has no customer owner.
     */
    private function owner(string $organization): ?PortalUser
    {
        return PortalMembership::where('organization_id', $organization)->where('role', 'owner')
            ->with('user')->orderBy('id')->first()?->user;
    }

    /**
     * Query purchasable WordPress Hosting plans.
     *
     * @return Builder<PortalPlan>
     */
    private function plans(): Builder
    {
        return PortalPlan::query()->where('service_type', WordPressHosting::ID)->where('enabled', true)
            ->whereNull('archived_at')
            ->where('currency', app(InstanceCurrency::class)->current()->currency)->orderBy('name');
    }

    /**
     * List the billing methods operators may choose, limited to the payment methods enabled in Customer Services.
     *
     * @return array<string, string> Billing method keys and labels.
     */
    private function billingMethods(): array
    {
        $enabled = app(CustomerSettings::class)->paymentMethods();
        $methods = [];
        if (in_array('invoice', $enabled, true)) {
            $methods['invoice'] = Copy::text('pages.customer-portals.provision-billing.invoice');
        }
        if (in_array('subscription', $enabled, true)) {
            $methods['checkout_link'] = Copy::text('pages.customer-portals.provision-billing.checkout_link');
        }

        return $methods;
    }
}
