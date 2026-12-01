<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\LoginRateLimiter;
use MM\Aeris\Actions\UserTwoFactorRedirect;

class UserSessionController extends AuthenticatedSessionController
{
    /**
     * Use the user guard independently of the management guard.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct(Auth::guard('web'));
    }

    /**
     * Show the user login page.
     *
     * @return View
     */
    public function show(): View
    {
        return view('aeris::auth.user-login');
    }

    /**
     * Use Fortify's authentication pipeline with a user-specific challenge.
     *
     * @param  mixed  $request
     * @return mixed
     */
    protected function loginPipeline($request)
    {
        return (new Pipeline(app()))->send($request)->through([
            EnsureLoginIsNotThrottled::class,
            UserTwoFactorRedirect::class,
            new AttemptToAuthenticate(Auth::guard('web'), app(LoginRateLimiter::class)),
            PrepareAuthenticatedSession::class,
        ]);
    }

    /**
     * Sign out the user without signing out an independent management session.
     *
     * @param  Request  $request
     * @return RedirectResponse
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->forget(['user_mfa_proof', 'user.password_confirmed_at', 'user.password_intended', 'user.fortify_challenge', 'user.social_intent']);
        $request->session()->regenerate();

        return redirect()->route('user.login');
    }
}
