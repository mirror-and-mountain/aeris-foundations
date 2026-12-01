<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Laravel\Fortify\Actions\ConfirmPassword;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Rules\ValidUserPassword;
use MM\Aeris\Services\UpdateAccountDetails;

class UserSecurityController extends Controller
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
        $emailChanged = $updater->update($request->user('web'), $data, $extensions);

        return redirect()->route('user.security')->with('status', $emailChanged
            ? 'Account updated. Verify your new email address to create organizations or accept invitations.'
            : 'Account updated.');
    }

    /**
     * Let a user replace a directly assigned password.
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
            throw ValidationException::withMessages(['current_password' => 'The current password was incorrect.']);
        }
        $user->forceFill(['password' => $data['password']])->saveOrFail();
        $request->session()->regenerate();
        $request->session()->forget('user.password_confirmed_at');

        return redirect()->route('user.security')->with('status', 'Password changed. Confirm your new password to continue.');
    }

    /**
     * Show the user's password confirmation form.
     *
     * @return View
     */
    public function passwordForm(): View
    {
        return view('aeris::auth.user-confirm-password');
    }

    /**
     * Confirm the password using Fortify's user-guard action.
     *
     * @param  Request  $request
     * @param  ConfirmPassword  $confirm
     * @return RedirectResponse
     */
    public function confirmPassword(Request $request, ConfirmPassword $confirm): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);
        if (! $confirm(Auth::guard('web'), $request->user('web'), $data['password'])) {
            return back()->withErrors(['password' => 'The password was incorrect.']);
        }
        $request->session()->put('user.password_confirmed_at', time());

        $destination = $request->session()->pull('user.password_intended', route('user.security', absolute: false));
        if (! is_string($destination) || ! str_starts_with($destination, '/user/') || str_starts_with($destination, '//')) {
            $destination = route('user.security', absolute: false);
        }

        return redirect()->to($destination);
    }

    /**
     * Show user two-factor enrollment and recovery options.
     *
     * @param  Request  $request
     * @return View
     */
    public function show(Request $request): View
    {
        return view('aeris::auth.user-security', [
            'user' => $request->user('web'),
            'linkedProviders' => $request->user('web')->socialAccounts()->pluck('provider')->all(),
        ]);
    }

    /**
     * Start two-factor enrollment through Fortify.
     *
     * @param  Request  $request
     * @param  EnableTwoFactorAuthentication  $enable
     * @return RedirectResponse
     */
    public function enable(Request $request, EnableTwoFactorAuthentication $enable): RedirectResponse
    {
        $enable($request->user('web'));

        return redirect()->route('user.security')->with('status', 'Scan the code and confirm setup.');
    }

    /**
     * Confirm enrollment through Fortify and record session MFA proof.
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
        $request->session()->put('user_mfa_proof', $user->mfaSessionProof());

        return redirect()->route('user.security')->with('status', 'Two-factor authentication enabled.');
    }

    /**
     * Disable optional two-factor authentication through Fortify.
     *
     * @param  Request  $request
     * @param  DisableTwoFactorAuthentication  $disable
     * @return RedirectResponse
     */
    public function disable(Request $request, DisableTwoFactorAuthentication $disable): RedirectResponse
    {
        abort_if($request->user('web')->organizations()->where('require_mfa', true)->exists(), 403, 'An organization requires two-factor authentication.');
        $disable($request->user('web'));
        $request->session()->forget('user_mfa_proof');

        return redirect()->route('user.security')->with('status', 'Two-factor authentication disabled.');
    }
}
