<?php

namespace MM\Aeris\Auth\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Auth\Rules\ValidUserPassword;
use MM\Aeris\Auth\Services\UpdateAccountDetails;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;

class ManagementSecurityController extends Controller
{
    /**
     * Update the signed-in user's name and email address.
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
        $extensions = app(FormFields::class)->validate('user', 'update', $request);
        $updater->update($request->user('web'), $data, $extensions);

        return redirect()->route('management.security')->with('status', Copy::text('messages.users.security.account-updated'));
    }

    /**
     * Let a user replace their initial password.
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
        $user = $request->user('web');
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => Copy::text('messages.users.security.the-current-password-was-incorrect')]);
        }
        DB::transaction(function () use ($user, $data): void {
            $user->forceFill(['password' => $data['password']])->saveOrFail();
            app(AlertEvents::class)->account($user, AlertType::PasswordChanged);
        });
        $request->session()->regenerate();
        $request->session()->forget('auth.password_confirmed_at');

        return redirect()->route('management.security')->with('status', Copy::text('messages.users.security.password-changed-confirm-your-new-password-to'));
    }

    /**
     * Show MFA enrollment and recovery options.
     *
     * @param  Request  $request
     * @return View
     */
    public function show(Request $request): View
    {
        return view('aeris::auth.security', ['user' => $request->user('web')]);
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
        $user = $request->user('web');
        $enable($user);

        return redirect()->route('management.security')->with('status', $user->hasEnabledTwoFactorAuthentication()
            ? Copy::text('messages.users.security.two-factor-authentication-is-already-enabled')
            : Copy::text('messages.users.security.scan-the-code-and-confirm-setup-to'));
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
        $user = $request->user('web');
        $confirm($user, $data['code']);
        $request->session()->put('management_mfa_proof', $user->mfaSessionProof());

        return redirect()->route('management.security')->with('status', Copy::text('messages.users.security.two-factor-authentication-enabled'));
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
        abort_if(PortalSetting::managementMfaRequired(), 403, Copy::text('messages.shared.guards.two-factor-authentication-is-required-for-management'));
        $disable($request->user('web'));
        $request->session()->forget('management_mfa_proof');

        return redirect()->route('management.security')->with('status', Copy::text('messages.users.security.two-factor-authentication-disabled'));
    }
}
