<?php

namespace MM\Aeris\Auth\Responses;

use Illuminate\Http\Request;
use Laravel\Fortify\Http\Responses\LoginResponse;
use LogicException;
use MM\Aeris\Portal\Models\PortalSetting;
use Symfony\Component\HttpFoundation\Response;

class ManagementLoginResponse extends LoginResponse
{
    /**
     * Send accounts requiring MFA enrollment directly to setup after password login.
     *
     * @param  Request  $request  The authenticated login request.
     * @return Response The login response or required enrollment redirect.
     */
    public function toResponse($request): Response
    {
        $user = $request->user('web');
        if ($user === null) {
            throw new LogicException('Management login completed without an authenticated user.');
        }
        $request->session()->forget(['auth.password_confirmed_at', 'management_mfa_proof', 'aeris_operator_challenge_id']);
        if (PortalSetting::managementMfaRequired() && ! $user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put('auth.password_confirmed_at', time());

            return $request->wantsJson()
                ? response()->json(['two_factor' => false])
                : redirect()->route('management.security');
        }

        return parent::toResponse($request);
    }
}
