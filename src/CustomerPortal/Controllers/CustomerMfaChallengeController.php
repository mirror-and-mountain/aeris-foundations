<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerInvitationReturn;
use MM\Aeris\Http\Controllers\Controller;

class CustomerMfaChallengeController extends Controller
{
    /**
     * Display a pending customer MFA challenge.
     *
     * @param  Request  $request  Browser session.
     * @return Response|RedirectResponse
     */
    public function show(Request $request): Response|RedirectResponse
    {
        if (! $this->pending($request)) {
            return redirect()->route('customer.login');
        }

        return response()->view('aeris::customer.mfa-challenge')->header('Cache-Control', 'no-store');
    }

    /**
     * Display the recovery code form for a pending customer MFA challenge.
     *
     * @param  Request  $request  Browser session.
     * @return Response|RedirectResponse
     */
    public function recovery(Request $request): Response|RedirectResponse
    {
        if (! $this->pending($request)) {
            return redirect()->route('customer.login');
        }

        return response()->view('aeris::customer.mfa-recovery')->header('Cache-Control', 'no-store');
    }

    /**
     * Verify the challenge and authenticate only the customer guard.
     *
     * @param  Request  $request  Challenge input and browser session.
     * @param  TwoFactorAuthenticationProvider  $provider  Fortify authenticator provider.
     * @return RedirectResponse
     */
    public function verify(Request $request, TwoFactorAuthenticationProvider $provider): RedirectResponse
    {
        $pending = $this->pending($request);
        if (! $pending) {
            return redirect()->route('customer.login');
        }
        $data = $request->validate([
            'code' => ['nullable', 'string', 'digits:6', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:100', 'required_without:code'],
        ]);
        $user = DB::transaction(function () use ($pending, $data, $provider): ?PortalUser {
            $user = PortalUser::whereKey($pending['id'])->lockForUpdate()->first();
            if (! $user || ! $user->hasEnabledTwoFactorAuthentication()
                || ! hash_equals($pending['password_version'], hash_hmac('sha256', $user->password, config('app.key')))
                || ! hash_equals($pending['secret_proof'], $user->mfaSessionProof())) {
                return null;
            }
            $valid = false;
            if (! empty($data['recovery_code'])) {
                foreach ($user->recoveryCodes() as $code) {
                    if (hash_equals($code, $data['recovery_code'])) {
                        $user->replaceRecoveryCode($code);
                        $valid = true;
                        break;
                    }
                }
            } elseif (! empty($data['code'])) {
                $valid = $provider->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $data['code']);
            }
            if (! $valid) {
                throw ValidationException::withMessages(empty($data['recovery_code'])
                    ? ['code' => 'The authentication code was invalid.']
                    : ['recovery_code' => 'The recovery code was invalid.']);
            }

            return $user;
        });
        if (! $user) {
            $request->session()->forget('customer_mfa_pending');

            return redirect()->route('customer.login');
        }
        Auth::guard('customer')->login($user);
        $request->session()->regenerate();
        $request->session()->forget('customer_mfa_pending');
        $request->session()->put([
            'customer_password_version' => hash_hmac('sha256', $user->password, config('app.key')),
            'customer_mfa_proof' => $user->mfaSessionProof(),
        ]);

        return app(CustomerInvitationReturn::class)->redirect($request, $user)
            ?? redirect()->route('customer.organizations.index');
    }

    /**
     * Resolve an unexpired and well-formed pending customer challenge.
     *
     * @param  Request  $request  Browser session.
     * @return array|null
     */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get('customer_mfa_pending');
        if (! is_array($pending) || ! isset($pending['id'], $pending['password_version'], $pending['secret_proof'], $pending['expires'])
            || ! is_string($pending['password_version']) || ! is_string($pending['secret_proof'])
            || ! is_numeric($pending['expires']) || $pending['expires'] < time()) {
            $request->session()->forget('customer_mfa_pending');

            return null;
        }

        return $pending;
    }
}
