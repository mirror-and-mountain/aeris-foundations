<?php

namespace MM\Aeris\Http\Responses;

use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use LogicException;

class UserTwoFactorLoginResponse implements TwoFactorLoginResponse
{
    /**
     * Record MFA completion for the signed-in user session.
     *
     * @param  mixed  $request
     * @return mixed
     */
    public function toResponse($request)
    {
        $user = Auth::guard('web')->user();
        if ($user === null) {
            throw new LogicException('User MFA completed without an authenticated user.');
        }
        $request->session()->put('user_mfa_proof', $user->mfaSessionProof());

        return $request->wantsJson()
            ? response()->noContent()
            : redirect()->route('user.home');
    }
}
