<?php

namespace MM\Aeris\Actions;

use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\LoginRateLimiter;

class UserTwoFactorRedirect extends RedirectIfTwoFactorAuthenticatable
{
    /**
     * Use the user guard for Fortify's credential verification.
     *
     * @param  LoginRateLimiter  $limiter
     * @return void
     */
    public function __construct(LoginRateLimiter $limiter)
    {
        parent::__construct(Auth::guard('web'), $limiter);
    }

    /**
     * Direct a verified user first factor to the user challenge.
     *
     * @param  mixed  $request
     * @param  mixed  $user
     * @return mixed
     */
    protected function twoFactorChallengeResponse($request, $user)
    {
        $request->session()->put([
            'login.id' => $user->getKey(),
            'login.remember' => $request->boolean('remember'),
        ]);
        TwoFactorAuthenticationChallenged::dispatch($user);

        return $request->wantsJson()
            ? response()->json(['two_factor' => true])
            : redirect()->route('user.two-factor.login');
    }
}
