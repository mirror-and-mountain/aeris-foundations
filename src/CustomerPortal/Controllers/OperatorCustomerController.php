<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerInvitations;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\OrganizationAccess;

class OperatorCustomerController extends Controller
{
    /**
     * Associate an existing customer or invite a new customer by email.
     *
     * @param  Request  $request  Customer email and role.
     * @param  Organization  $organization  Authorized organization.
     * @param  OrganizationAccess  $organizations  Operator authorization boundary.
     * @param  CustomerAccess  $access  Customer site assignment validation.
     * @param  CustomerInvitations  $invitations  Invitation mail delivery.
     * @return RedirectResponse Confirmation or delivery error.
     */
    public function store(Request $request, Organization $organization, OrganizationAccess $organizations, CustomerAccess $access, CustomerInvitations $invitations): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:254'], 'role' => ['required', 'in:owner,reader,site_admin'],
            'site_ids' => ['sometimes', 'array'], 'site_ids.*' => ['required', 'integer', 'distinct']]);
        $email = strtolower($data['email']);
        $token = bin2hex(random_bytes(32));
        $invitation = DB::transaction(function () use ($request, $organization, $organizations, $access, $data, $email, $token): ?PortalInvitation {
            $org = $organizations->lockForManagement($organization->id, null);
            $ids = $access->validateSites($org, $data['role'], $data['site_ids'] ?? []);
            $customer = PortalUser::where('email', $email)->first();
            if ($customer && PortalMembership::where('organization_id', $org->id)->where('portal_user_id', $customer->id)->exists()) {
                throw ValidationException::withMessages(['email' => 'That user is already a member.']);
            }
            PortalInvitation::where('organization_id', $org->id)->where('email', $email)
                ->whereNull('accepted_at')->where('expires_at', '>', now())->update(['expires_at' => now()]);
            if ($customer) {
                $member = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => $data['role']]);
                $member->sites()->sync($ids);

                return null;
            }

            return PortalInvitation::create(['organization_id' => $org->id, 'issuer_type' => 'operator',
                'operator_invited_by' => $request->user('web')->id, 'email' => $email, 'role' => $data['role'],
                'site_ids' => $ids, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(7)]);
        });
        if ($invitation === null) {
            return back()->with('status', 'Existing user added to the organisation.');
        }
        if (! $invitations->send($invitation, $token)) {
            return back()->withErrors(['email' => 'The invitation was recorded, but email delivery failed. Send a new invitation to retry.']);
        }

        return back()->with('status', 'Invitation sent to the new user.');
    }
}
