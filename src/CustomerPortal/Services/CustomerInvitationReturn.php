<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalUser;

class CustomerInvitationReturn
{
    /**
     * Preserve an invitation for the invited account while it authenticates.
     *
     * @param  Request  $request  Current browser session.
     * @param  PortalInvitation  $invitation  Valid invitation.
     * @param  string  $token  Raw invitation token.
     * @return void
     */
    public function remember(Request $request, PortalInvitation $invitation, #[\SensitiveParameter] string $token): void
    {
        $request->session()->put('customer_invitation_return', [
            'id' => $invitation->id, 'email' => $invitation->email, 'token' => Crypt::encryptString($token),
            'expires' => min($invitation->expires_at->timestamp, time() + 1800),
        ]);
    }

    /**
     * Return only the intended customer to a still-valid invitation, without accepting it.
     *
     * @param  Request  $request  Authenticated browser session.
     * @param  PortalUser  $user  Authenticated customer.
     * @return RedirectResponse|null
     */
    public function redirect(Request $request, PortalUser $user): ?RedirectResponse
    {
        $saved = $request->session()->get('customer_invitation_return');
        if (! is_array($saved) || ! isset($saved['id'], $saved['email'], $saved['token'], $saved['expires'])
            || ! is_string($saved['email']) || ! is_string($saved['token']) || ! is_numeric($saved['expires'])
            || $saved['expires'] <= time()) {
            $request->session()->forget('customer_invitation_return');

            return null;
        }
        if ($user->email !== $saved['email']) {
            return null;
        }
        $request->session()->forget('customer_invitation_return');
        try {
            $token = Crypt::decryptString($saved['token']);
        } catch (DecryptException) {
            return null;
        }
        if (! preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            return null;
        }
        if (! PortalInvitation::whereKey($saved['id'])->where('email', $user->email)
            ->where('token_hash', hash('sha256', $token))->whereNull('accepted_at')
            ->where('expires_at', '>', now())->exists()) {
            return null;
        }

        return redirect()->route('customer.invitations.show', $token)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
