<?php

namespace MM\Aeris\Auth\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

class ManagementTwoFactorRecoveryController
{
    /**
     * Display the recovery code form for a pending management 2FA challenge.
     *
     * @param  TwoFactorLoginRequest  $request  Request carrying the pending challenge session.
     * @return Response|RedirectResponse
     */
    public function __invoke(TwoFactorLoginRequest $request): Response|RedirectResponse
    {
        if (! $request->hasChallengedUser()) {
            return redirect()->route('login');
        }

        return response()->view('aeris::auth.challenge-recovery')->header('Cache-Control', 'no-store');
    }
}
