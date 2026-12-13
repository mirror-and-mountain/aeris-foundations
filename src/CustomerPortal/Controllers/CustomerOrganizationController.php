<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\Http\Controllers\Controller;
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
        return view('aeris::customer.organizations', ['memberships' => $request->user('customer')->memberships()->with('organization')->get()]);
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
     * Show authorized sites and, for owners, members and available plans.
     *
     * @param  Request  $request  Customer session.
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View
     */
    public function show(Request $request, int $organization, CustomerAccess $access): View
    {
        $membership = $access->membership($request, $organization);
        $org = $membership->organization;
        $sites = $access->sites($membership)->with('environments')->orderBy('title')->get();

        return view('aeris::customer.organization', [
            'organization' => $org, 'membership' => $membership, 'sites' => $sites,
            'members' => $membership->role === 'owner' ? PortalMembership::where('organization_id', $organization)->with(['user', 'sites'])->get() : collect(),
            'plans' => $membership->role === 'owner' ? PortalPlan::where('enabled', true)->whereNull('archived_at')->orderBy('name')->get() : collect(),
            'requests' => $membership->role === 'owner' ? $org->customerRequests()->latest()->get() : collect(),
            'mode' => app(CustomerSettings::class)->values()['plan_mode'],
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
        $record = $access->sites($membership)->with('environments')->findOrFail($site);

        return view('aeris::customer.site', ['site' => $record, 'organization' => $membership->organization]);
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
        DB::transaction(function () use ($request, $organization, $membership, $access, $data): void {
            $org = $access->lockOwner($request, $organization);
            $member = PortalMembership::where('organization_id', $organization)->lockForUpdate()->findOrFail($membership);
            $ids = $access->validateSites($org, $data['role'], $data['site_ids'] ?? []);
            $access->assertOwnerRemains($member, $data['role']);
            $member->update(['role' => $data['role']]);
            $member->sites()->sync($ids);
        });

        return back()->with('status', 'Membership updated.');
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
        DB::transaction(function () use ($request, $organization, $membership, $access): void {
            $access->lockOwner($request, $organization);
            $member = PortalMembership::where('organization_id', $organization)->lockForUpdate()->findOrFail($membership);
            $access->assertOwnerRemains($member, null);
            $member->delete();
        });

        return redirect()->route('customer.organizations.index')->with('status', 'Membership removed.');
    }
}
