<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Models;

class CustomerMfaController extends Controller
{
    /**
     * Show password-protected MFA management.
     *
     * @param  Request  $request  Customer session.
     * @param  CustomerMfaPolicy  $policy  Organization policy service.
     * @return Response
     */
    public function show(Request $request, CustomerMfaPolicy $policy): Response
    {
        return response()->view('aeris::customer.mfa', [
            'user' => $request->user('customer'),
            'unlocked' => $this->unlocked($request),
            'required' => $policy->requiredForUser($request->user('customer')),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Confirm the customer's password before managing secrets.
     *
     * @param  Request  $request  Password confirmation.
     * @return RedirectResponse
     */
    public function unlock(Request $request): RedirectResponse
    {
        $data = $request->validate(['current_password' => ['required', 'string']]);
        if (! Hash::check($data['current_password'], $request->user('customer')->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password was incorrect.']);
        }
        $request->session()->put('customer_mfa_manage_until', [
            'expires' => time() + 300,
            'user' => $request->user('customer')->getKey(),
            'password_version' => hash_hmac('sha256', $request->user('customer')->password, config('app.key')),
        ]);

        return redirect()->route('customer.mfa.show');
    }

    /**
     * Start authenticator enrollment.
     *
     * @param  Request  $request  Password-confirmed session.
     * @param  EnableTwoFactorAuthentication  $enable  Fortify enrollment action.
     * @return RedirectResponse
     */
    public function enable(Request $request, EnableTwoFactorAuthentication $enable): RedirectResponse
    {
        abort_unless($this->unlocked($request), 403);
        $enable($request->user('customer'));

        return redirect()->route('customer.mfa.show')->with('status', 'Scan the code and confirm setup.');
    }

    /**
     * Confirm enrollment with an authenticator code.
     *
     * @param  Request  $request  Authenticator input.
     * @param  ConfirmTwoFactorAuthentication  $confirm  Fortify confirmation action.
     * @return RedirectResponse
     */
    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): RedirectResponse
    {
        abort_unless($this->unlocked($request), 403);
        $data = $request->validate(['code' => ['required', 'string', 'digits:6']]);
        $user = $request->user('customer');
        try {
            $confirm($user, $data['code']);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages($exception->errors());
        }
        $request->session()->put('customer_mfa_proof', $user->mfaSessionProof());

        return redirect()->route('customer.mfa.show')->with('status', 'Two-factor authentication enabled.');
    }

    /**
     * Disable MFA only if no organization requires it.
     *
     * @param  Request  $request  Password-confirmed session.
     * @param  DisableTwoFactorAuthentication  $disable  Fortify disabling action.
     * @param  CustomerMfaPolicy  $policy  Organization policy service.
     * @return RedirectResponse
     */
    public function disable(Request $request, DisableTwoFactorAuthentication $disable, CustomerMfaPolicy $policy): RedirectResponse
    {
        abort_unless($this->unlocked($request), 403);
        $user = $request->user('customer');
        DB::transaction(function () use ($user, $policy, $disable): void {
            Models::organization()::whereIn('id', $user->memberships()->select('organization_id'))->orderBy('id')->lockForUpdate()->get();
            abort_if($policy->requiredForUser($user), 403, 'An organization requires two-factor authentication.');
            $disable($user);
        });
        $request->session()->forget('customer_mfa_proof');

        return redirect()->route('customer.mfa.show')->with('status', 'Two-factor authentication disabled.');
    }

    /**
     * Replace all recovery codes for an enrolled customer.
     *
     * @param  Request  $request  Password-confirmed session.
     * @param  GenerateNewRecoveryCodes  $generate  Fortify recovery code action.
     * @return RedirectResponse
     */
    public function regenerate(Request $request, GenerateNewRecoveryCodes $generate): RedirectResponse
    {
        abort_unless($this->unlocked($request), 403);
        $user = $request->user('customer');
        abort_unless($user->hasEnabledTwoFactorAuthentication(), 403);
        $generate($user);

        return redirect()->route('customer.mfa.show')->with('status', 'Recovery codes regenerated. Previous codes no longer work.');
    }

    /**
     * Check the password confirmation belongs to the current customer and password.
     *
     * @param  Request  $request  Customer session.
     * @return bool
     */
    private function unlocked(Request $request): bool
    {
        $confirmation = $request->session()->get('customer_mfa_manage_until');
        $user = $request->user('customer');

        return is_array($confirmation) && isset($confirmation['expires'], $confirmation['user'], $confirmation['password_version'])
            && $confirmation['expires'] > time() && $confirmation['user'] === $user->getKey()
            && is_string($confirmation['password_version'])
            && hash_equals($confirmation['password_version'], hash_hmac('sha256', $user->password, config('app.key')));
    }
}
