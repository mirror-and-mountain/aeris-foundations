<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSshKey;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Sites\Services\EnvironmentIssues;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use RuntimeException;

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
     * Create an organization and its first owner atomically.
     *
     * @param  Request  $request  Organization name.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $organization = DB::transaction(function () use ($data, $request) {
            $slug = Str::limit(Str::slug($data['name']), 70, '') ?: 'organization';
            $organization = Models::organization()::create(['name' => $data['name'], 'slug' => $slug.'-'.Str::lower(Str::random(12))]);
            PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $request->user('customer')->id, 'role' => 'owner']);

            return $organization;
        });

        return redirect()->route('customer.organizations.show', $organization->id)->with('status', 'Organization created.');
    }

    /**
     * Show the authorized organization tab and its scoped data.
     *
     * @param  Request  $request  Customer session.
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View|RedirectResponse
     */
    public function show(Request $request, int $organization, CustomerAccess $access): View|RedirectResponse
    {
        $membership = $access->membership($request, $organization, $request->routeIs(
            'customer.organizations.users', 'customer.organizations.settings', 'customer.organizations.requests', 'customer.organizations.orders',
            'customer.legacy.organizations.users', 'customer.legacy.organizations.settings', 'customer.legacy.organizations.requests', 'customer.legacy.organizations.orders'
        ));
        if ($membership->role === 'owner'
            && $request->routeIs('customer.organizations.show', 'customer.legacy.organizations.show')
            && in_array($request->query('checkout'), ['returned', 'cancelled'], true)) {
            return redirect()->route('customer.organizations.orders', ['organization' => $organization, 'checkout' => $request->query('checkout')]);
        }
        $org = $membership->organization;
        $sites = $access->sites($membership)->with('environments')->orderBy('title')->get();
        $purchases = $membership->role === 'owner' ? PortalPurchase::where('organization_id', $organization)
            ->where('state', '!=', 'superseded')->with('siteRequest')->latest()->get() : collect();
        $requests = $membership->role === 'owner' ? $org->customerRequests()->whereDoesntHave('purchase')->latest()->get() : collect();
        $requestSearch = '';
        $requestStatus = 'all';
        $requestStatuses = ['pending', 'provisioning', 'submitted', 'recovery_required', 'rejected', 'cancelled'];
        $orderSearch = '';
        $orderStatus = 'all';
        $orderStatuses = [
            'selecting', 'holding', 'awaiting_payment', 'checkout_uncertain', 'unavailable',
            'release_pending', 'hold_release_pending', 'paid', 'awaiting_setup', 'provisioning', 'waiting_root',
            'submitted', 'ready', 'refund_required', 'cancelled',
        ];
        if ($request->routeIs('customer.organizations.orders', 'customer.legacy.organizations.orders')) {
            $filters = $request->validate([
                'q' => ['nullable', 'string', 'max:100'],
                'status' => ['nullable', 'string', Rule::in(['all', ...$orderStatuses])],
            ]);
            $orderSearch = trim($filters['q'] ?? '');
            $orderStatus = $filters['status'] ?? 'all';
            $purchases = $purchases->filter(function (PortalPurchase $purchase) use ($orderSearch, $orderStatus): bool {
                $state = in_array($purchase->state, ['checkout', 'released'], true) ? 'awaiting_payment' : $purchase->state;
                $matchesStatus = $orderStatus === 'all' || $state === $orderStatus;
                $site = $purchase->siteRequest;

                return $matchesStatus && ($orderSearch === '' || collect([$site->title, $site->slug, $site->plan_snapshot['name']])
                    ->contains(fn (string $value) => Str::contains($value, $orderSearch, true)));
            });
        }
        if ($request->routeIs('customer.organizations.requests', 'customer.legacy.organizations.requests')) {
            $filters = $request->validate([
                'q' => ['nullable', 'string', 'max:100'],
                'status' => ['nullable', 'string', Rule::in(['all', ...$requestStatuses])],
            ]);
            $requestSearch = trim($filters['q'] ?? '');
            $requestStatus = $filters['status'] ?? 'all';
            $requests = $requests->filter(fn ($siteRequest): bool => ($requestStatus === 'all' || $siteRequest->status === $requestStatus)
                && ($requestSearch === '' || collect([$siteRequest->title, $siteRequest->slug, $siteRequest->plan_snapshot['name']])
                    ->contains(fn (string $value) => Str::contains($value, $requestSearch, true))));
        }

        return view('aeris::customer.organization', [
            'organization' => $org, 'membership' => $membership, 'sites' => $sites,
            'members' => $membership->role === 'owner' ? PortalMembership::where('organization_id', $organization)->with(['user', 'sites'])->get() : collect(),
            'requests' => $requests, 'requestSearch' => $requestSearch, 'requestStatus' => $requestStatus, 'requestStatuses' => $requestStatuses,
            'purchases' => $purchases, 'orderSearch' => $orderSearch, 'orderStatus' => $orderStatus, 'orderStatuses' => $orderStatuses,
            'mode' => app(CustomerSettings::class)->values()['plan_mode'],
            'ownerCount' => $membership->role === 'owner' ? PortalMembership::where('organization_id', $organization)->where('role', 'owner')->count() : 0,
        ]);
    }

    /**
     * Show a site only after applying both organization and site assignments.
     *
     * @param  Request  $request  Customer session.
     * @param  int  $organization  Organization identifier.
     * @param  int  $site  Site identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View
     */
    public function site(Request $request, int $organization, int $site, CustomerAccess $access): View
    {
        $membership = $access->membership($request, $organization);
        $record = $access->sites($membership)->findOrFail($site);
        $data = app(SiteEnvironmentOperations::class)->recordData($record, true);
        $canManage = $access->canManage($membership);

        $development = $record->environments->firstWhere('name', 'development');
        $sshStatus = null;
        $sshHost = null;
        if ($development && $membership->organization->allow_customer_ssh && $canManage) {
            try {
                $sshStatus = app(SiteEnvironmentOperations::class)->workerForIndividual($development)->developmentSSH($development->worker_site_slug);
                $sshHost = CloudflareSSHHostname::where('site_environment_id', $development->id)->where('state', 'configured')->value('hostname');
            } catch (RuntimeException) {
                $sshStatus = null;
            }
        }

        return view('aeris::customer.site', $data + ['organization' => $membership->organization,
            'membership' => $membership, 'development' => $development, 'sshStatus' => $sshStatus, 'sshHost' => $sshHost,
            'customerView' => true, 'customerOwner' => $membership->role === 'owner', 'canManageSites' => $canManage,
            'localSite' => false, 'siteTableMode' => 'management', 'backUrl' => route('customer.organizations.show', $organization),
            'sshKeys' => $development ? PortalSshKey::where('site_environment_id', $development->id)
                ->where('portal_user_id', $request->user('customer')->id)->first()?->public_keys ?? [] : []]);
    }

    /**
     * Check an environment against its worker and clear only what the worker proves.
     *
     * @param  Request  $request  Authenticated customer request.
     * @param  int  $organization  Organization identifier.
     * @param  int  $site  Site identifier.
     * @param  int  $environment  Environment identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  EnvironmentIssues  $issues  Shared issue resolver.
     * @return RedirectResponse The customer-safe outcome.
     */
    public function checkEnvironment(Request $request, int $organization, int $site, int $environment, CustomerAccess $access, EnvironmentIssues $issues): RedirectResponse
    {
        $membership = $access->membership($request, $organization);
        abort_unless(in_array($membership->role, ['owner', 'site_admin'], true), 403);
        $record = $access->sites($membership)->findOrFail($site);
        $outcome = $issues->resolve($record->environments()->findOrFail($environment));
        if (! $outcome['resolved']) {
            return back()->withErrors(['environment' => Copy::text('pages.shared.issues.customer-outcome')]);
        }

        return back()->with('status', Copy::text('pages.shared.issues.customer-resolved'));
    }

    /**
     * Update a member while preserving the last owner and valid site assignments.
     *
     * @param  Request  $request  Membership input.
     * @param  int  $organization  Organization identifier.
     * @param  int  $membership  Membership identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse
     */
    public function updateMember(Request $request, int $organization, int $membership, CustomerAccess $access): RedirectResponse
    {
        $data = $request->validate(['role' => ['required', 'in:owner,reader,site_admin'], 'site_ids' => ['sometimes', 'array'],
            'site_ids.*' => ['required', 'integer', 'distinct']]);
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
            $member->update(['role' => $data['role']]);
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
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerSsh  $ssh  Reconciliation service.
     * @return RedirectResponse Confirmation or pending reconciliation warning.
     */
    public function updateCustomerSsh(Request $request, int $organization, CustomerAccess $access, CustomerSsh $ssh): RedirectResponse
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
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse Confirmation.
     */
    public function updateCustomerVscode(Request $request, int $organization, CustomerAccess $access): RedirectResponse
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
     * @param  int  $organization  Organization identifier.
     * @param  int  $membership  Membership identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse
     */
    public function removeMember(Request $request, int $organization, int $membership, CustomerAccess $access): RedirectResponse
    {
        $ssh = app(CustomerSsh::class);
        $ids = DB::transaction(function () use ($request, $organization, $membership, $access, $ssh): array {
            $access->lockOwner($request, $organization);
            $member = PortalMembership::where('organization_id', $organization)->lockForUpdate()->findOrFail($membership);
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
