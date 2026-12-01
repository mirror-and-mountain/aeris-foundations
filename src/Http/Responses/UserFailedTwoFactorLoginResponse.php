<?php

namespace MM\Aeris\Http\Responses;

use Laravel\Fortify\Http\Responses\FailedTwoFactorLoginResponse;

class UserFailedTwoFactorLoginResponse extends FailedTwoFactorLoginResponse
{
    /**
     * Keep failed user challenges in the user realm.
     *
     * @param  mixed  $request
     * @return mixed
     */
    public function toResponse($request)
    {
        if ($request->wantsJson()) {
            return parent::toResponse($request);
        }
        [$key, $message] = $request->filled('recovery_code')
            ? ['recovery_code', __('The provided two factor recovery code was invalid.')]
            : ['code', __('The provided two factor authentication code was invalid.')];

        return redirect()->route('user.two-factor.login')->withErrors([$key => $message]);
    }
}
