<?php

namespace MM\Aeris\Http\Responses;

use Illuminate\Http\Request;
use Laravel\Fortify\Http\Responses\LoginResponse;
use LogicException;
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
        $user = $request->user('management');
        if ($user === null) {
            throw new LogicException('Management login completed without an authenticated user.');
        }
        if (config('aeris.management_require_mfa') && ! $user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put('auth.password_confirmed_at', time());

            return $request->wantsJson()
                ? response()->json(['two_factor' => false])
                : redirect()->route('management.security');
        }

        return parent::toResponse($request);
    }
}
