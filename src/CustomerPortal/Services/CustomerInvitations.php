<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Organizations\Models\Organization;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

class CustomerInvitations
{
    /**
     * Add an existing customer or record an operator invitation inside the caller's transaction.
     *
     * @param  Organization  $organization  Locked or newly created organization.
     * @param  string  $email  Normalized customer email.
     * @param  string  $role  Validated customer role.
     * @param  array<int, string>  $siteIds  Validated site assignments.
     * @param  int|null  $operatorId  Inviting operator, or null for an API token.
     * @param  string  $token  Raw one-time token.
     * @return PortalInvitation|null The invitation, or null when an existing user was added.
     */
    public function recordForOperator(Organization $organization, string $email, string $role, array $siteIds, ?int $operatorId, #[\SensitiveParameter] string $token): ?PortalInvitation
    {
        $customer = PortalUser::where('email', $email)->first();
        if ($customer && PortalMembership::where('organization_id', $organization->id)->where('portal_user_id', $customer->id)->exists()) {
            throw ValidationException::withMessages(['email' => 'That user is already a member.']);
        }
        PortalInvitation::where('organization_id', $organization->id)->where('email', $email)
            ->whereNull('accepted_at')->where('expires_at', '>', now())->update(['expires_at' => now()]);
        if ($customer) {
            $member = PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => $role]);
            $member->sites()->sync($siteIds);

            return null;
        }

        return PortalInvitation::create(['organization_id' => $organization->id, 'issuer_type' => $operatorId === null ? 'api' : 'operator',
            'operator_invited_by' => $operatorId, 'email' => $email, 'role' => $role,
            'site_ids' => $siteIds, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(7)]);
    }

    /**
     * Send the one-time invitation without storing or logging its token.
     *
     * @param  PortalInvitation  $invitation  Recorded invitation.
     * @param  string  $token  Raw one-time token.
     * @return bool Whether mail delivery was accepted.
     */
    public function send(PortalInvitation $invitation, #[\SensitiveParameter] string $token): bool
    {
        $url = route('customer.invitations.show', $token);
        try {
            app(CustomerMail::class)->raw("You have been invited to a customer organization. Open this one-time link within seven days:\n\n".$url,
                fn ($message) => $message->to($invitation->email)->subject('Customer organization invitation'));
        } catch (Throwable $exception) {
            Log::warning('Customer invitation email could not be sent.', [
                'exception' => $exception instanceof TransportExceptionInterface ? 'transport' : 'unexpected',
                'code' => (int) $exception->getCode(),
            ]);

            return false;
        }

        return true;
    }
}
