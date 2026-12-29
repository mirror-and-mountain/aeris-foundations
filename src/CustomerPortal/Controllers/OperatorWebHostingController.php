<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Models\ServiceOffer;
use MM\Aeris\CustomerPortal\Services\CustomerCheckout;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\CustomerPortal\ServiceTypes\WebHosting;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use RuntimeException;

class OperatorWebHostingController extends Controller
{
    /**
     * Show the form that provisions Web Hosting for a customer organization on one of its plans.
     *
     * @param  Request  $request  Operator request, optionally preselecting an organization.
     * @return View
     */
    public function create(Request $request): View
    {
        abort_unless(isset(app(Features::class)->serviceTypes()[WebHosting::ID]), 404);

        return view('aeris::customer.operator-provision-web-hosting', [
            'organizations' => Models::organization()::query()->orderBy('name')->get(),
            'selectedOrganization' => $request->query('organization'),
            'plans' => $this->plans()->get(),
            'billingMethods' => $this->billingMethods(),
            'environmentSizes' => EnvironmentSizes::current(),
        ]);
    }

    /**
     * Provision Web Hosting for a customer and bill via a Stripe-hosted invoice.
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
        abort_unless(isset(app(Features::class)->serviceTypes()[WebHosting::ID]), 404);
        $input = $request->all();
        unset($request['password'], $request['password_confirmation']);
        $application = $this->orderApplication($input);
        $data = validator($input, [
            'organization' => ['required', 'ulid'],
            'plan' => ['required', 'integer', 'min:1'],
            'period' => ['required', 'in:monthly,yearly'],
            'application' => ['nullable', 'string', 'max:32'],
            'location' => ['nullable', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'cloudflare_zone_id' => ['nullable', 'string', 'regex:/\A[a-f0-9]{32}\z/'],
            'billing' => ['required', 'string', Rule::in(array_keys($this->billingMethods()))],
        ] + ($application === null ? [] : app(ApplicationRegistry::class)->administratorRules($application)))->validate();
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
                    'application' => $data['application'] ?? null, 'payment_method' => 'invoice', 'operator' => true,
                    'cloudflare_zone_id' => $data['cloudflare_zone_id'] ?? null]);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['checkout' => Copy::text('pages.customer-portals.order-unavailable')]);
        }
        $fulfillment->completeSetup($purchase->id, array_intersect_key($data, array_flip(['admin_user', 'admin_email', 'password'])), fn () => null);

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
     * Resolve the application an operator order will provision, so administrator fields are validated only when it needs one.
     *
     * @param  array<string, mixed>  $input  Raw order input.
     * @return string|null The application, or null when the plan or application is invalid and later validation reports it.
     */
    private function orderApplication(array $input): ?string
    {
        $plan = is_numeric($input['plan'] ?? null) ? $this->plans()->find((int) $input['plan']) : null;
        if ($plan === null) {
            return null;
        }
        try {
            return PortalPlan::resolveApplication($input['application'] ?? null, $plan->allowedApplications());
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Query purchasable Web Hosting plans.
     *
     * @return Builder<PortalPlan>
     */
    private function plans(): Builder
    {
        return PortalPlan::query()->where('service_type', WebHosting::ID)->where('enabled', true)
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
