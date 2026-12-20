<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Models\ServiceOffer;
use MM\Aeris\CustomerPortal\Services\CustomerCheckout;
use MM\Aeris\CustomerPortal\Services\CustomerFailureLog;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\CustomerMail;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\CustomerPortal\ServiceTypes\WordPressHosting;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use RuntimeException;
use Throwable;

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
     * Provision WordPress Hosting for a customer, or email its owner a checkout link.
     *
     * Invoice orders hold capacity and provision immediately with the operator's
     * administrator credentials. Checkout-link orders become an offer the owner reviews and pays for
     * in the customer portal, because worker capacity can only be held for an hour.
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
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'billing' => ['required', 'string', Rule::in(array_keys($this->billingMethods()))],
            'admin_user' => ['exclude_if:billing,checkout_link', 'required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['exclude_if:billing,checkout_link', 'required', 'email:rfc', 'max:254'],
            'password' => ['exclude_if:billing,checkout_link', 'required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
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
        if ($data['billing'] === 'invoice' && $owner->email_verified_at === null) {
            throw ValidationException::withMessages(['organization' => Copy::text('pages.customer-portals.provision-owner-unverified')]);
        }
        if ($data['billing'] === 'checkout_link') {
            return $this->offer($request, $organization->id, $plan, $owner, $data);
        }
        try {
            $purchase = $checkout->place($organization->id, $owner,
                fn () => Models::organization()::query()->lockForUpdate()->findOrFail($organization->id),
                ['plan' => $plan->id, 'period' => $data['period'], 'slug' => $data['slug'], 'title' => $data['title'],
                    'payment_method' => $data['billing']]);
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
     * Record a checkout-link offer and email the organization owner a link to review and pay for it.
     *
     * @param  Request  $request  Operator request.
     * @param  string  $organization  Organization identifier.
     * @param  PortalPlan  $plan  Offered plan.
     * @param  PortalUser  $owner  Organization owner who pays.
     * @param  array<string, mixed>  $data  Validated order input.
     * @return RedirectResponse Orders list with delivery status.
     */
    private function offer(Request $request, string $organization, PortalPlan $plan, PortalUser $owner, array $data): RedirectResponse
    {
        $price = $plan->{$data['period'].'_price'};
        if (! is_int($price) || $price < 1) {
            throw ValidationException::withMessages(['period' => 'That billing period is not available for this plan.']);
        }
        $offer = DB::transaction(function () use ($request, $organization, $plan, $owner, $data): ServiceOffer {
            Models::organization()::query()->lockForUpdate()->findOrFail($organization);
            $currency = app(InstanceCurrency::class)->current(true)->currency;
            $plan = PortalPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            if (! $plan->enabled || $plan->archived_at !== null || $plan->currency !== $currency) {
                throw ValidationException::withMessages(['plan' => Copy::text('pages.customer-portals.provision-plan-unavailable')]);
            }
            try {
                $plan->snapshot();
            } catch (ValidationException) {
                throw ValidationException::withMessages(['plan' => Copy::text('pages.customer-portals.provision-plan-unavailable')]);
            }
            if (Site::where('slug', $data['slug'])->exists() || PortalPurchase::where('reserved_slug', $data['slug'])->exists()
                || ServiceOffer::where('state', 'open')->where('service_type', WordPressHosting::ID)->get()
                    ->contains(fn (ServiceOffer $offer): bool => ($offer->details['slug'] ?? null) === $data['slug'])) {
                throw ValidationException::withMessages(['slug' => 'This site slug is already in use.']);
            }

            return ServiceOffer::create(['service_type' => WordPressHosting::ID, 'organization_id' => $organization,
                'portal_plan_id' => $plan->id, 'portal_user_id' => $owner->id, 'created_by' => $request->user('web')->id,
                'period' => $data['period'], 'details' => ['title' => $data['title'], 'slug' => $data['slug']]]);
        });
        $url = route('customer.offers.show', [$organization, $offer->id]);
        try {
            app(CustomerMail::class)->raw(Copy::text('pages.customer-portals.offer-email', ['plan' => $plan->name, 'site' => $data['title']])."\n\n".$url,
                fn ($message) => $message->to($owner->email)->subject(Copy::text('pages.customer-portals.offer-email-subject')));
        } catch (Throwable $exception) {
            CustomerFailureLog::record('offer.email', $exception);

            return redirect()->route('customer-orders.index')
                ->withErrors(['offer' => Copy::text('pages.customer-portals.offer-email-failed', ['url' => $url])]);
        }

        return redirect()->route('customer-orders.index')
            ->with('status', Copy::text('pages.customer-portals.offer-sent', ['email' => $owner->email]));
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
