<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use Throwable;

class CustomerInvitations
{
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
            Mail::raw("You have been invited to a customer organization. Open this one-time link within seven days:\n\n".$url,
                fn ($message) => $message->to($invitation->email)->subject('Customer organization invitation'));
        } catch (Throwable) {
            Log::warning('Customer invitation email could not be sent.');

            return false;
        }

        return true;
    }
}
