<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

class UserChallengeController extends TwoFactorAuthenticatedSessionController
{
    /**
     * Use the user guard to complete Fortify's challenge.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct(Auth::guard('web'));
    }

    /**
     * Show the challenge only after a valid user first factor.
     *
     * @param  TwoFactorLoginRequest  $request
     * @return View|RedirectResponse
     */
    public function show(TwoFactorLoginRequest $request): View|RedirectResponse
    {
        return $request->hasChallengedUser()
            ? view('aeris::auth.user-challenge')
            : redirect()->route('user.login');
    }
}
