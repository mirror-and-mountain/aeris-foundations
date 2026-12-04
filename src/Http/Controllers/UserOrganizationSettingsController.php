<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\OrganizationLifecycle;
use MM\Aeris\Support\Copy;

class UserOrganizationSettingsController extends Controller
{
    /**
     * Show the organization creation form.
     *
     * @return View
     */
    public function create(): View
    {
        abort_unless(config('aeris.user_organization_creation_enabled'), 404);

        return view('aeris::user.organization-settings', ['organization' => null]);
    }

    /**
     * Create an organization owned by the verified user.
     *
     * @param  Request  $request
     * @param  OrganizationLifecycle  $lifecycle
     * @return RedirectResponse
     */
    public function store(Request $request, OrganizationLifecycle $lifecycle): RedirectResponse
    {
        abort_unless(config('aeris.user_organization_creation_enabled'), 404);
        $organization = $lifecycle->createForUser($request->user('web'), $lifecycle->details($request));

        return redirect()->route('user.organizations.show', $organization->id)->with('status', Copy::text('messages.user-organization-settings-controller.organization-created-125eab1'));
    }

    /**
     * Show organization settings to an owner.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  OrganizationAccess  $access
     * @return View
     */
    public function edit(Request $request, int $organization, OrganizationAccess $access): View
    {
        $organization = $access->lockForManagement($organization, $request->user('web'));
        abort_unless($organization->pivot->role === OrganizationRole::Owner, 403);

        return view('aeris::user.organization-settings', ['organization' => $organization]);
    }

    /**
     * Update an organization's name and slug.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  OrganizationLifecycle  $lifecycle
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function update(Request $request, int $organization, OrganizationLifecycle $lifecycle, OrganizationAccess $access): RedirectResponse
    {
        $membership = $access->lockForManagement($organization, $request->user('web'));
        abort_unless($membership->pivot->role === OrganizationRole::Owner, 403);
        $lifecycle->update($organization, $request->user('web'), $lifecycle->details($request, $organization));

        return back()->with('status', Copy::text('messages.user-organization-settings-controller.organization-updated-2903758'));
    }

    /**
     * Delete an organization only after explicit slug confirmation.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  OrganizationLifecycle  $lifecycle
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $organization, OrganizationLifecycle $lifecycle, OrganizationAccess $access): RedirectResponse
    {
        $membership = $access->lockForManagement($organization, $request->user('web'));
        abort_unless($membership->pivot->role === OrganizationRole::Owner, 403);
        $data = $request->validate(['confirmation' => ['required', 'string'], 'delete_last_accounts' => ['prohibited']]);
        $user = $request->user('web');
        $lifecycle->delete($organization, $user, $data['confirmation']);

        return redirect()->route('user.home')->with('status', Copy::text('messages.user-organization-settings-controller.organization-deleted-user-accounts-were-retained-18b8308'));
    }
}
