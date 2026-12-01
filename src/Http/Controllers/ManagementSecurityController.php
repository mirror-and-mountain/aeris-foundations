<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Rules\ValidUserPassword;
use MM\Aeris\Services\UpdateAccountDetails;

class ManagementSecurityController extends Controller
{
    /**
     * Update the signed-in portal user's name and email address.
     *
     * @param  Request  $request  The authenticated, password-confirmed request.
     * @param  UpdateAccountDetails  $updater  The atomic account updater.
     * @return RedirectResponse
     */
    public function updateProfile(Request $request, UpdateAccountDetails $updater): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
        ]);
        $extensions = app(FormFields::class)->validate('portal_user', 'update', $request);
        $updater->update($request->user('management'), $data, $extensions);

        return redirect()->route('management.security')->with('status', 'Account updated.');
    }

    /**
     * Let a portal user replace their initial password.
     *
     * @param  Request  $request
     * @return RedirectResponse
     */
    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::min(12), new ValidUserPassword],
        ]);
        $user = $request->user('management');
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password was incorrect.']);
        }
        $user->forceFill(['password' => $data['password']])->saveOrFail();
        $request->session()->regenerate();
        $request->session()->forget('auth.password_confirmed_at');

        return redirect()->route('management.security')->with('status', 'Password changed. Confirm your new password to continue.');
    }

    /**
     * Show MFA enrollment and recovery options.
     *
     * @param  Request  $request
     * @return View
     */
    public function show(Request $request): View
    {
        return view('aeris::auth.management-security', ['user' => $request->user('management')]);
    }

    /**
     * Start enrollment without claiming MFA is enabled before code confirmation.
     *
     * @param  Request  $request  The signed-in account request.
     * @param  EnableTwoFactorAuthentication  $enable  Fortify's enrollment action.
     * @return RedirectResponse The pending enrollment or already-enabled status.
     */
    public function enable(Request $request, EnableTwoFactorAuthentication $enable): RedirectResponse
    {
        $user = $request->user('management');
        $enable($user);

        return redirect()->route('management.security')->with('status', $user->hasEnabledTwoFactorAuthentication()
            ? 'Two-factor authentication is already enabled.'
            : 'Scan the code and confirm setup to enable two-factor authentication.');
    }

    /**
     * Confirm enrollment using a valid authenticator code.
     *
     * @param  Request  $request
     * @param  ConfirmTwoFactorAuthentication  $confirm
     * @return RedirectResponse
     */
    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'digits:6']]);
        $user = $request->user('management');
        $confirm($user, $data['code']);
        $request->session()->put('management_mfa_proof', $user->mfaSessionProof());

        return redirect()->route('management.security')->with('status', 'Two-factor authentication enabled.');
    }

    /**
     * Disable MFA only when it is not required by the operator.
     *
     * @param  Request  $request
     * @param  DisableTwoFactorAuthentication  $disable
     * @return RedirectResponse
     */
    public function disable(Request $request, DisableTwoFactorAuthentication $disable): RedirectResponse
    {
        abort_if(config('aeris.management_require_mfa'), 403, 'Two-factor authentication is required for management accounts.');
        $disable($request->user('management'));
        $request->session()->forget('management_mfa_proof');

        return redirect()->route('management.security')->with('status', 'Two-factor authentication disabled.');
    }
}
