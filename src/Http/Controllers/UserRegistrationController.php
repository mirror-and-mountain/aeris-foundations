<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\Services\CreateUserAccount;

class UserRegistrationController extends Controller
{
    /**
     * Show registration when independent organization creation is enabled.
     *
     * @return View
     */
    public function create(): View
    {
        abort_unless(config('aeris.user_organization_creation_enabled'), 404);

        return view('aeris::auth.user-register');
    }

    /**
     * Create an independent unverified user without an organization.
     *
     * @param  Request  $request
     * @param  CreateUserAccount  $creator
     * @return RedirectResponse
     */
    public function store(Request $request, CreateUserAccount $creator): RedirectResponse
    {
        abort_unless(config('aeris.user_organization_creation_enabled'), 404);
        $creator->create($request);

        return redirect()->route('user.login')->with('status', 'Account created. Sign in and verify your email before creating an organization.');
    }
}
