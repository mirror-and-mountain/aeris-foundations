<?php

namespace MM\Aeris\Auth\Responses;

use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;

class ManagementFailedTwoFactorLoginResponse implements FailedTwoFactorLoginResponse
{
    /**
     * Return a failed management 2FA attempt to the page the code was entered on.
     *
     * @param  mixed  $request
     * @return RedirectResponse
     *
     * @throws ValidationException
     */
    public function toResponse($request)
    {
        $recovery = $request->filled('recovery_code');
        [$key, $message] = $recovery
            ? ['recovery_code', __('The provided two factor recovery code was invalid.')]
            : ['code', __('The provided two factor authentication code was invalid.')];

        if ($request->wantsJson()) {
            throw ValidationException::withMessages([$key => [$message]]);
        }

        return redirect()->route($recovery ? 'two-factor.recovery' : 'two-factor.login')->withErrors([$key => $message]);
    }
}
