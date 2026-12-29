<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\Alerts\Services\AlertRecipientGroups;
use MM\Aeris\Analytics\Services\AnalyticsAccess;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\CustomerPortal\Services\StripeCustomerForOrganization;
use MM\Aeris\CustomerPortal\ServiceTypes\WebHosting;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Services\BillingContact;
use MM\Aeris\Sites\Services\EnvironmentIssues;
use MM\Aeris\Sites\Services\IssueActions;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class CustomerOrganizationController extends Controller
{
    /**
     * List only organizations belonging to the signed-in customer.
     *
     * @param  Request  $request  Customer session.
     * @return View
     */
    public function index(Request $request): View
    {
        return view('aeris::customer.organizations', ['memberships' => $request->user('customer')->memberships()
            ->whereIn('organization_id', app(CustomerMfaPolicy::class)->accessibleOrganizationIds($request))->with('organization')->get()]);
    }

    /**
     * Show the customer organization creation form.
     *
     * @return View
     */
    public function create(): View
    {
        return view('aeris::customer.organization.create');
    }

    /**
     * Create an organization, its billing contact and its first owner atomically.
     *
     * @param  Request  $request  Organization name and billing contact.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        $contact = app(BillingContact::class);
        $data = $request->validate(['name' => ['required', 'string', 'max:100']] + $contact->rules(true, false));
        $organization = DB::transaction(function () use ($data, $request, $contact) {
            $slug = Str::limit(Str::slug($data['name']), 70, '') ?: 'organization';
            $organization = Models::organization()::create(['name' => $data['name'], 'slug' => $slug.'-'.Str::lower(Str::random(12))]);
            $organization->forceFill($contact->normalize($data) + ['billing_contact_updated_at' => now()])->save();
            PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $request->user('customer')->id, 'role' => 'owner']);

            return $organization;
        });

        return redirect()->route('customer.organizations.show', $organization->id)->with('status', 'Organization created.');
    }

    /**
     * Save the organisation billing contact and push it to the organisation's Stripe customer.
     *
     * @param  Request  $request  Billing contact form.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Owner authorization.
     * @param  BillingContact  $contact  Contact validation and normalisation.
     * @return RedirectResponse
     */
    public function updateBillingContact(Request $request, string $organization, CustomerAccess $access, BillingContact $contact): RedirectResponse
    {
        $data = $request->validate($contact->rules());
        DB::transaction(function () use ($request, $organization, $access, $contact, $data): void {
            $access->lockOwner($request, $organization)->forceFill($contact->normalize($data) + ['billing_contact_updated_at' => now()])->save();
        });

        return back()->with('status', app(StripeCustomerForOrganization::class)->syncContactMessage($organization));
    }

    /**
     * Show the authorized organization tab and its scoped data.
     *
     * @param  Request  $request  Customer session.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View|RedirectResponse
     */
    public function show(Request $request, string $organization, CustomerAccess $access): View|RedirectResponse
    {
        $membership = $access->membership($request, $organization, $request->routeIs(
            'customer.organizations.users', 'customer.organizations.settings', 'customer.organizations.orders',
            'customer.legacy.organizations.users', 'customer.legacy.organizations.settings', 'customer.legacy.organizations.orders'
        ));
        if ($request->routeIs('customer.organizations.orders', 'customer.legacy.organizations.orders')) {
            return redirect()->to(route('customer.billing.show', ['organization' => $organization] + $request->query()).'#orders');
        }
        if ($membership->role === 'owner'
            && $request->routeIs('customer.organizations.show', 'customer.legacy.organizations.show')
            && in_array($request->query('checkout'), ['returned', 'cancelled'], true)) {
            return redirect()->route('customer.billing.show', ['organization' => $organization, 'checkout' => $request->query('checkout')]);
        }
        $org = $membership->organization;
        $sites = $access->sites($membership)->with('environments')->orderBy('title')->get();
        $notifications = $request->routeIs('customer.organizations.settings', 'customer.legacy.organizations.settings')
            ? AlertRecipientGroup::where('scope', AlertRecipientGroups::customerOrganizationScope($organization))->first() : null;

        return view('aeris::customer.organization', [
            'organization' => $org, 'membership' => $membership, 'sites' => $sites,
            'webHostingAvailable' => $request->routeIs('customer.organizations.show', 'customer.legacy.organizations.show')
                && isset(app(Features::class)->serviceTypes()[WebHosting::ID]),
            'members' => $membership->role === 'owner' ? PortalMembership::where('organization_id', $organization)->with(['user', 'sites'])->get() : collect(),
            'paymentMethods' => app(CustomerSettings::class)->paymentMethods(),
            'billingContactPending' => $request->routeIs('customer.organizations.settings', 'customer.legacy.organizations.settings')
                && PortalBillingAccount::where('organization_id', $organization)->exists()
                && app(StripeCustomerForOrganization::class)->pending($organization),
            'notificationEvents' => $notifications?->events ?? [],
            'notificationRecipients' => $notifications?->recipients ?? [mb_strtolower($request->user('customer')->email)],
            'ownerCount' => $membership->role === 'owner' ? PortalMembership::where('organization_id', $organization)->where('role', 'owner')->count() : 0,
        ]);
    }

    /**
     * Show a customer record only to an owner of its organization.
     *
     * @param  Request  $request  Authenticated customer session.
     * @param  string  $organization  Organization identifier.
     * @param  int  $membership  Membership identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View
     */
    public function showMember(Request $request, string $organization, int $membership, CustomerAccess $access): View
    {
        $owner = $access->membership($request, $organization, true);
        $member = PortalMembership::query()->where('organization_id', $owner->organization_id)
            ->with(['user', 'sites'])->findOrFail($membership);

        return view('aeris::customer.organization.member', [
            'organization' => $owner->organization,
            'member' => $member,
        ]);
    }

    /**
     * Show a site only after applying both organization and site assignments.
     *
     * @param  Request  $request  Customer session.
     * @param  string  $organization  Organization identifier.
     * @param  string  $site  Site identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View
     */
    public function site(Request $request, string $organization, string $site, CustomerAccess $access): View
    {
        $membership = $access->membership($request, $organization);
        $record = $access->sites($membership)->findOrFail($site);
        $data = app(SiteEnvironmentOperations::class)->recordData($record, true);
        $canManage = $access->canManage($membership);
        $alertGroup = in_array($membership->role, ['owner', 'site_admin'], true)
            ? AlertRecipientGroup::where('scope', AlertRecipientGroups::customerSiteScope($membership, $record->id))->first() : null;

        return view('aeris::customer.site', $data + ['organization' => $membership->organization,
            'membership' => $membership,
            'siteAlertEvents' => $alertGroup?->events ?? [],
            'siteAlertRecipients' => $alertGroup?->recipients ?? [mb_strtolower($request->user('customer')->email)],
            'customerView' => true, 'customerOwner' => $membership->role === 'owner', 'canManageSites' => $canManage,
            'siteTableMode' => 'management', 'backUrl' => route('customer.organizations.show', $organization)]);
    }

    /**
     * Check an environment against its worker and clear only what the worker proves.
     *
     * @param  Request  $request  Authenticated customer request.
     * @param  string  $organization  Organization identifier.
     * @param  string  $site  Site identifier.
     * @param  int  $environment  Environment identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  EnvironmentIssues  $issues  Shared issue resolver.
     * @return RedirectResponse The customer-safe outcome.
     */
    public function checkEnvironment(Request $request, string $organization, string $site, int $environment, CustomerAccess $access, EnvironmentIssues $issues): RedirectResponse
    {
        $membership = $access->membership($request, $organization);
        abort_unless(in_array($membership->role, ['owner', 'site_admin'], true), 403);
        $record = $access->sites($membership)->findOrFail($site);
        $instance = $record->environments()->findOrFail($environment);
        if (! IssueActions::forCustomer(true)->allows('environment.check', $record, $instance)) {
            return back()->withErrors(['environment' => Copy::text('pages.shared.issues.outcomes.changed')]);
        }
        $outcome = $issues->resolve($instance);
        if (! $outcome['resolved']) {
            return back()->withErrors(['environment' => Copy::text('pages.shared.issues.customer-outcome')]);
        }

        return back()->with('status', Copy::text('pages.shared.issues.customer-resolved'));
    }

    /**
     * Update a member while preserving the last owner and valid site assignments.
     *
     * @param  Request  $request  Membership input.
     * @param  string  $organization  Organization identifier.
     * @param  int  $membership  Membership identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse
     */
    public function updateMember(Request $request, string $organization, int $membership, CustomerAccess $access): RedirectResponse
    {
        $data = $request->validate(['role' => ['required', 'in:owner,reader,site_admin'], 'site_ids' => ['sometimes', 'array'],
            'site_ids.*' => ['required', 'ulid', 'distinct'], 'analytics_access' => ['sometimes', 'nullable', Rule::in(AnalyticsAccess::LEVELS)]]);
        $ssh = app(CustomerSsh::class);
        $ids = DB::transaction(function () use ($request, $organization, $membership, $access, $data, $ssh): array {
            $org = $access->lockOwner($request, $organization);
            $member = PortalMembership::where('organization_id', $organization)->lockForUpdate()->findOrFail($membership);
            if ((int) $member->portal_user_id === (int) $request->user('customer')->id && $member->role !== $data['role']) {
                throw ValidationException::withMessages(['role' => 'You cannot change your own role.']);
            }
            $ids = $access->validateSites($org, $data['role'], $data['site_ids'] ?? []);
            $access->assertOwnerRemains($member, $data['role']);
            $environments = $ssh->markOrganization($organization);
            $ssh->pruneMember($member, $data['role'], $ids);
            $member->update(['role' => $data['role']] + (array_key_exists('analytics_access', $data) ? ['analytics_access' => $data['analytics_access']] : []));
            $member->sites()->sync($ids);

            return $environments;
        });
        $failed = false;
        foreach ($ids as $id) {
            $failed = ! $ssh->reconcile($id) || $failed;
        }
        if ($failed) {
            return back()->withErrors(['ssh' => 'Membership changed, but SSH access could not be revoked on every worker. Retry is pending.']);
        }

        return back()->with('status', 'Membership updated.');
    }

    /**
     * Save the organization SSH policy and reconcile affected worker access.
     *
     * @param  Request  $request  Policy choice.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerSsh  $ssh  Reconciliation service.
     * @return RedirectResponse Confirmation or pending reconciliation warning.
     */
    public function updateCustomerSsh(Request $request, string $organization, CustomerAccess $access, CustomerSsh $ssh): RedirectResponse
    {
        $data = $request->validate(['allow_customer_ssh' => ['required', 'boolean']]);
        $ids = DB::transaction(function () use ($request, $organization, $access, $ssh, $data): array {
            $org = $access->lockOwner($request, $organization);
            $ids = $ssh->markOrganization($organization);
            $org->forceFill(['allow_customer_ssh' => (bool) $data['allow_customer_ssh']])->saveOrFail();

            return $ids;
        });
        $failed = false;
        foreach ($ids as $id) {
            $failed = ! $ssh->reconcile($id) || $failed;
        }
        if ($failed) {
            return back()->withErrors(['ssh' => 'The policy was saved, but SSH access could not be reconciled on every worker. Access may still be active; retry is pending.']);
        }

        return back()->with('status', 'Customer SSH policy updated.');
    }

    /**
     * Save whether owners and site administrators may open VS Code editing on Development.
     *
     * @param  Request  $request  Policy choice.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse Confirmation.
     */
    public function updateCustomerVscode(Request $request, string $organization, CustomerAccess $access): RedirectResponse
    {
        $data = $request->validate(['allow_customer_vscode' => ['required', 'boolean']]);
        DB::transaction(fn () => $access->lockOwner($request, $organization)
            ->forceFill(['allow_customer_vscode' => (bool) $data['allow_customer_vscode']])->saveOrFail());

        return back()->with('status', Copy::text('pages.customer-portals.customer-vscode-saved'));
    }

    /**
     * Remove a member without removing the last owner.
     *
     * @param  Request  $request  Customer session.
     * @param  string  $organization  Organization identifier.
     * @param  int  $membership  Membership identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse
     */
    public function removeMember(Request $request, string $organization, int $membership, CustomerAccess $access): RedirectResponse
    {
        $ssh = app(CustomerSsh::class);
        $ids = DB::transaction(function () use ($request, $organization, $membership, $access, $ssh): array {
            $access->lockOwner($request, $organization);
            $member = PortalMembership::where('organization_id', $organization)->lockForUpdate()->findOrFail($membership);
            if ((int) $member->portal_user_id === (int) $request->user('customer')->id) {
                throw ValidationException::withMessages(['role' => Copy::text('messages.customers.cannot-remove-yourself')]);
            }
            $access->assertOwnerRemains($member, null);
            $environments = $ssh->markOrganization($organization);
            $ssh->pruneMember($member, null);
            $member->delete();

            return $environments;
        });
        $failed = false;
        foreach ($ids as $id) {
            $failed = ! $ssh->reconcile($id) || $failed;
        }
        if ($failed) {
            return back()->withErrors(['ssh' => 'Membership removed, but SSH access could not be revoked on every worker. Retry is pending.']);
        }

        return redirect()->route('customer.organizations.index')->with('status', 'Membership removed.');
    }
}
