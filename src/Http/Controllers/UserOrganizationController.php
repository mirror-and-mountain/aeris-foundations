<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\OrganizationInvitation;
use MM\Aeris\Services\CreateOrganizationUser;
use MM\Aeris\Services\ManageOrganizationMembership;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\SendOrganizationInvitation;
use MM\Aeris\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;

class UserOrganizationController extends Controller
{
    /**
     * Create a user directly for an organization owned by the actor.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  CreateOrganizationUser  $creator
     * @return RedirectResponse
     */
    public function createUser(Request $request, int $organization, CreateOrganizationUser $creator): RedirectResponse
    {
        $creator->create($request, $organization, $request->user('web'));

        return back()->with('status', Copy::text('messages.user-organization-controller.user-created-share-the-initial-password-securely-c18b053'));
    }

    /**
     * List only organizations belonging to the current user.
     *
     * @param  Request  $request
     * @return View
     */
    public function index(Request $request): View
    {
        return view('aeris::user.home', ['organizations' => $request->user('web')->organizations()->orderBy('name')->get()]);
    }

    /**
     * Show sites only after membership and the organization's MFA policy are checked.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @return View
     */
    public function show(Request $request, int $organization): View
    {
        $organization = $request->user('web')->organizations()->whereKey($organization)->firstOrFail();
        if ($organization->require_mfa && ! $request->user('web')->hasEnabledTwoFactorAuthentication()) {
            return view('aeris::user.organization-mfa', ['organization' => $organization]);
        }
        if (in_array($organization->pivot->role, [OrganizationRole::Owner, OrganizationRole::Admin], true)) {
            $organization->loadCount(['users', 'domains']);
        }

        return view('aeris::user.organization', [
            'organization' => $organization,
            'sites' => $organization->sites()->with('environments')->orderBy('title')->get(),
        ]);
    }

    /**
     * Show a site belonging to an organization available to the signed-in user.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $site
     * @return View
     */
    public function showSite(Request $request, int $organization, int $site): View
    {
        $organization = $request->user('web')->organizations()->whereKey($organization)->firstOrFail();
        if ($organization->require_mfa && ! $request->user('web')->hasEnabledTwoFactorAuthentication()) {
            return view('aeris::user.organization-mfa', ['organization' => $organization]);
        }

        return view('aeris::sites.show', [
            'organization' => $organization,
            'siteTableMode' => 'user',
            'backUrl' => route('user.organizations.show', $organization->id),
            'localSite' => false,
        ] + app(SiteEnvironmentOperations::class)->recordData($organization->sites()->findOrFail($site)));
    }

    /**
     * Show member management to eligible organization administrators.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @return View
     */
    public function manage(Request $request, int $organization): View
    {
        $organization = $this->managedOrganization($request, $organization);
        $filters = $request->validate(['member_search' => ['nullable', 'string', 'max:100'], 'member_role' => ['nullable', Rule::enum(OrganizationRole::class)]]);
        $members = $organization->users();
        if ($search = $filters['member_search'] ?? null) {
            $members->where(fn ($query) => $query->where('users.name', 'like', '%'.$search.'%')->orWhere('users.email', 'like', '%'.$search.'%'));
        }
        if ($role = $filters['member_role'] ?? null) {
            $members->wherePivot('role', $role);
        }

        return view('aeris::user.organization-members', [
            'organization' => $organization,
            'members' => $members->orderBy('name')->orderBy('users.id')->paginate(25, ['users.*'], 'members_page')->withQueryString(),
            'invitations' => OrganizationInvitation::query()->whereBelongsTo($organization, 'organization')
                ->whereNull('accepted_at')->where('expires_at', '>', now())->latest()->get(),
        ]);
    }

    /**
     * Show the options for adding people to an organization.
     *
     * @param  Request  $request  The signed-in user's request.
     * @param  int  $organization  The organization identifier.
     * @return View The add-people page.
     */
    public function addMember(Request $request, int $organization): View
    {
        $organization = $this->managedOrganization($request, $organization);
        abort_unless($organization->pivot->role === OrganizationRole::Owner, 403);

        return view('aeris::user.organization-add-member', ['organization' => $organization]);
    }

    /**
     * Invite a user without allowing administrators to grant privileged roles.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  SendOrganizationInvitation  $sender
     * @return RedirectResponse
     */
    public function invite(Request $request, int $organization, SendOrganizationInvitation $sender): RedirectResponse
    {
        $organization = $this->managedOrganization($request, $organization);
        abort_unless($organization->pivot->role === OrganizationRole::Owner, 403);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(OrganizationRole::class)],
        ]);
        $sender->send($organization, $data['email'], $data['role'], $request->user('web'));

        return back()->with('status', Copy::text('messages.user-organization-controller.invitation-sent-96a2966'));
    }

    /**
     * Revoke an invitation within the caller's authority.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  OrganizationInvitation  $invitation
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function revoke(Request $request, int $organization, OrganizationInvitation $invitation, OrganizationAccess $access): RedirectResponse
    {
        DB::transaction(function () use ($request, $organization, $invitation, $access): void {
            $organization = $access->lockForManagement($organization, $request->user('web'));
            $invitation = OrganizationInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            abort_unless($invitation->organization_id === $organization->id && $invitation->accepted_at === null, 404);
            abort_if($organization->pivot->role === OrganizationRole::Admin
                && in_array($invitation->role, [OrganizationRole::Owner, OrganizationRole::Admin], true), 403);
            $invitation->delete();
        });

        return back()->with('status', Copy::text('messages.user-organization-controller.invitation-revoked-460e213'));
    }

    /**
     * Update the MFA policy for an organization the user administers.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function updateSecurity(Request $request, int $organization, OrganizationAccess $access): RedirectResponse
    {
        $organization = $this->managedOrganization($request, $organization);
        $data = $request->validate(['require_mfa' => ['required', 'boolean']]);
        if ($data['require_mfa'] && ! $request->user('web')->hasEnabledTwoFactorAuthentication()) {
            return back()->withErrors(['require_mfa' => Copy::text('messages.user-organization-controller.set-up-your-own-two-factor-authentication-8414f89')]);
        }
        DB::transaction(function () use ($request, $organization, $data, $access): void {
            $locked = $access->lockForManagement($organization->id, $request->user('web'));
            $locked->update(['require_mfa' => $data['require_mfa']]);
        });

        return back()->with('status', Copy::text('messages.user-organization-controller.organization-security-policy-saved-26ecc50'));
    }

    /**
     * Update or remove a membership within the user's authority.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $user
     * @param  ManageOrganizationMembership  $memberships
     * @return RedirectResponse
     */
    public function member(Request $request, int $organization, int $user, ManageOrganizationMembership $memberships): RedirectResponse
    {
        $this->managedOrganization($request, $organization);
        $data = $request->validate(['role' => ['required', Rule::in(array_merge(array_column(OrganizationRole::cases(), 'value'), ['remove']))], 'delete_last_account' => ['prohibited']]);
        $memberships->change($organization, $user, $data['role'] === 'remove' ? null : OrganizationRole::from($data['role']), $request->user('web'));

        return redirect()->route('user.home')->with('status', Copy::text('messages.user-organization-controller.membership-updated-bd24bfc'));
    }

    /**
     * Resolve membership, enforce the organization's MFA policy and require an administrative role.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return Organization
     */
    private function managedOrganization(Request $request, int $id): Organization
    {
        $organization = $request->user('web')->organizations()->whereKey($id)->firstOrFail();
        abort_if($organization->require_mfa && ! $request->user('web')->hasEnabledTwoFactorAuthentication(), 403, Copy::text('messages.guards.two-factor-authentication-is-required-dde0a82'));
        abort_unless(in_array($organization->pivot->role, [OrganizationRole::Owner, OrganizationRole::Admin], true), 403);

        return $organization;
    }
}
