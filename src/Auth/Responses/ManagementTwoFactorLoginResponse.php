<?php

namespace MM\Aeris\Auth\Responses;

use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use LogicException;

class ManagementTwoFactorLoginResponse implements TwoFactorLoginResponse
{
    /**
     * Record MFA completion for the signed-in management session.
     *
     * @param  mixed  $request
     * @return mixed
     */
    public function toResponse($request)
    {
        $user = Auth::guard('web')->user();
        if ($user === null) {
            throw new LogicException('Management MFA completed without an authenticated user.');
        }
        $request->session()->forget(['auth.password_confirmed_at', 'aeris_operator_challenge_id']);
        $request->session()->put('management_mfa_proof', $user->mfaSessionProof());

        return $request->wantsJson()
            ? response()->noContent()
            : redirect()->intended('/');
    }
}
