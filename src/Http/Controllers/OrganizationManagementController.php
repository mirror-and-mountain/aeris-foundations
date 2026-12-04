<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\OrganizationInvitation;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CreateOrganizationUser;
use MM\Aeris\Services\ManageOrganizationMembership;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\OrganizationLifecycle;
use MM\Aeris\Services\RemoveOrganizationDomain;
use MM\Aeris\Services\SendOrganizationInvitation;
use MM\Aeris\Services\SiteEnvironmentOperations;
use MM\Aeris\Services\WorkerUsage;
use MM\Aeris\Support\Copy;

class OrganizationManagementController extends Controller
{
    /**
     * Create a user directly within the selected organization.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  CreateOrganizationUser  $creator
     * @return RedirectResponse
     */
    public function createUser(Request $request, Organization $organization, CreateOrganizationUser $creator): RedirectResponse
    {
        $creator->create($request, $organization->id, null);

        return back()->with('status', Copy::text('messages.organization-management-controller.user-created-share-the-initial-password-securely-c18b053'));
    }

    /**
     * Add an existing user account to the organization.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  ManageOrganizationMembership  $memberships
     * @return RedirectResponse
     */
    public function addExistingUser(Request $request, Organization $organization, ManageOrganizationMembership $memberships): RedirectResponse
    {
        $data = $request->validate([
            'user_email' => ['required', 'email', 'max:255'],
            'user_role' => ['required', Rule::enum(OrganizationRole::class)],
        ]);
        $memberships->addExisting($organization->id, $data['user_email'], OrganizationRole::from($data['user_role']));

        return back()->with('status', Copy::text('messages.organization-management-controller.existing-user-added-to-the-organization-no-3c7e336'));
    }

    /**
     * Show members and management options for an organization.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @return View
     */
    public function show(Request $request, Organization $organization, WorkerUsage $workerUsage): View
    {
        if ($request->routeIs('organizations.people', 'organizations.people.add')) {
            abort_unless(PortalSetting::current()->usersEnabled(), 404);
        }
        $filters = $request->validate(['member_search' => ['nullable', 'string', 'max:100'], 'member_role' => ['nullable', Rule::enum(OrganizationRole::class)]]);
        $members = $organization->users();
        if ($search = $filters['member_search'] ?? null) {
            $members->where(fn ($query) => $query->where('users.name', 'like', '%'.$search.'%')->orWhere('users.email', 'like', '%'.$search.'%'));
        }
        if ($role = $filters['member_role'] ?? null) {
            $members->wherePivot('role', $role);
        }

        return view($request->user('management')->role === PortalRole::ViewOnly ? 'aeris::organizations.readonly' : 'aeris::organizations.show', [
            'organization' => $organization,
            'members' => $members->orderBy('name')->orderBy('users.id')->paginate(25, ['users.*'], 'members_page')->withQueryString(),
            'invitations' => OrganizationInvitation::query()->whereBelongsTo($organization, 'organization')
                ->whereNull('accepted_at')->where('expires_at', '>', now())->latest()->get(),
            'usersEnabled' => PortalSetting::current()->usersEnabled(),
            'domains' => $organization->domains()->with('cloudflareHostname')->orderBy('hostname')->get(),
            'sites' => $organization->sites()->with('environments')->orderBy('title')->get(),
            'onboardingRequests' => $organization->onboardingRequests()->orderByDesc('id')->get(),
            'workerAssignments' => $organization->workerAssignments()->with('workerConnection')->get(),
            'workersInUse' => $request->routeIs('organizations.workers')
                ? $organization->workerAssignments()->pluck('worker_connection_id')->filter(fn ($id) => $workerUsage->hasSites((int) $id, $organization->id))->all()
                : [],
            'workers' => WorkerConnection::query()->select(['id', 'name', 'server_label'])->orderBy('name')->get(),
        ]);
    }

    /**
     * Show a site belonging to an organization accessible to the portal user.
     *
     * @param  Organization  $organization
     * @param  int  $site
     * @return View
     */
    public function showSite(Organization $organization, int $site): View
    {
        return view('aeris::sites.show', [
            'organization' => $organization,
            'siteTableMode' => 'management',
            'backUrl' => route('organizations.show', $organization),
            'localSite' => false,
        ] + app(SiteEnvironmentOperations::class)->recordData($organization->sites()->findOrFail($site)));
    }

    /**
     * Update the organization's name and slug.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  OrganizationLifecycle  $lifecycle
     * @return RedirectResponse
     */
    public function updateDetails(Request $request, Organization $organization, OrganizationLifecycle $lifecycle): RedirectResponse
    {
        $lifecycle->update($organization->id, null, $lifecycle->details($request, $organization->id));

        return back()->with('status', Copy::text('messages.organization-management-controller.organization-updated-2903758'));
    }

    /**
     * Set an operator-defined domain claim limit without deleting existing claims.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function updateLimits(Request $request, Organization $organization, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate([
            'domain_limit' => ['nullable', 'integer', 'between:0,100000'],
            'site_limit' => ['sometimes', 'nullable', 'integer', 'between:0,100000'],
        ]);
        DB::transaction(function () use ($organization, $data, $access): void {
            $values = ['domain_limit' => $data['domain_limit'] ?? null];
            if (array_key_exists('site_limit', $data)) {
                $values['site_limit'] = $data['site_limit'];
            }
            $access->lockForManagement($organization->id, null)->update($values);
        });

        return back()->with('status', Copy::text('messages.organization-management-controller.organization-limits-updated-existing-domains-were-retained-decc2c9'));
    }

    /**
     * Record an operator's inspection of an uncertain onboarding delivery.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  int  $onboarding
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function reviewOnboarding(Request $request, Organization $organization, int $onboarding, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        DB::transaction(function () use ($organization, $onboarding, $access, $data): void {
            $organization = $access->lockForManagement($organization->id, null);
            if ($data['confirmation'] !== $organization->slug) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.organization-management-controller.enter-the-organization-slug-to-confirm-the-75bcfdf')]);
            }
            $record = $organization->onboardingRequests()->lockForUpdate()->findOrFail($onboarding);
            abort_unless($record->state === 'pending', 409);
            $record->state = 'reviewed';
            $record->saveOrFail();
        });

        return back()->with('status', Copy::text('messages.organization-management-controller.onboarding-delivery-marked-reviewed-no-invitation-or-27bd3e8'));
    }

    /**
     * Remove an unused domain after confirmed managed-hostname cleanup.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  int  $domain
     * @param  RemoveOrganizationDomain  $remover
     * @return RedirectResponse
     */
    public function removeDomain(Request $request, Organization $organization, int $domain, RemoveOrganizationDomain $remover): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $remover->remove($organization->id, $domain, null, $data['confirmation']);

        return back()->with('status', Copy::text('user.organization-domains.removed'));
    }

    /**
     * Delete an organization after explicit confirmation.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  OrganizationLifecycle  $lifecycle
     * @return RedirectResponse
     */
    public function destroy(Request $request, Organization $organization, OrganizationLifecycle $lifecycle): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'delete_last_accounts' => ['prohibited']]);
        $lifecycle->delete($organization->id, null, $data['confirmation']);

        return redirect()->route('organizations.index')->with('organization_created', 'Organization deleted. User accounts were retained.');
    }

    /**
     * Set the MFA policy for access to this organization.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function update(Request $request, Organization $organization, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['require_mfa' => ['required', 'boolean']]);
        DB::transaction(function () use ($organization, $data, $access): void {
            $access->lockForManagement($organization->id, null)->update(['require_mfa' => $data['require_mfa']]);
        });

        return back()->with('status', Copy::text('messages.organization-management-controller.organization-security-policy-saved-26ecc50'));
    }

    /**
     * Issue an expiring invitation without storing its plaintext token.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  SendOrganizationInvitation  $sender
     * @return RedirectResponse
     */
    public function invite(Request $request, Organization $organization, SendOrganizationInvitation $sender): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(OrganizationRole::class)],
        ]);
        $sender->send($organization, $data['email'], $data['role']);

        return back()->with('status', Copy::text('messages.organization-management-controller.invitation-sent-96a2966'));
    }

    /**
     * Revoke an invitation before it is accepted.
     *
     * @param  Organization  $organization
     * @param  OrganizationInvitation  $invitation
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function revoke(Organization $organization, OrganizationInvitation $invitation, OrganizationAccess $access): RedirectResponse
    {
        DB::transaction(function () use ($organization, $invitation, $access): void {
            $access->lockForManagement($organization->id, null);
            $invitation = OrganizationInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            abort_unless($invitation->organization_id === $organization->id && $invitation->accepted_at === null, 404);
            $invitation->delete();
        });

        return back()->with('status', Copy::text('messages.organization-management-controller.invitation-revoked-460e213'));
    }

    /**
     * Update or remove an organization membership.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  int  $user
     * @param  ManageOrganizationMembership  $memberships
     * @return RedirectResponse
     */
    public function member(Request $request, Organization $organization, int $user, ManageOrganizationMembership $memberships): RedirectResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(array_merge(array_column(OrganizationRole::cases(), 'value'), ['remove']))], 'delete_last_account' => ['prohibited']]);
        $memberships->change($organization->id, $user, $data['role'] === 'remove' ? null : OrganizationRole::from($data['role']), null);

        return back()->with('status', Copy::text('messages.organization-management-controller.membership-updated-bd24bfc'));
    }
}
