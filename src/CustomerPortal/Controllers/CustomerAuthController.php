<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerInvitationReturn;
use MM\Aeris\CustomerPortal\Services\CustomerMail;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\Http\Controllers\Controller;
use Throwable;

class CustomerAuthController extends Controller
{
    /**
     * Show the customer sign-in form.
     *
     * @return View
     */
    public function login(): View
    {
        return view('aeris::customer.auth', ['form' => 'login', 'registration' => (bool) app(CustomerSettings::class)->values()['self_registration']]);
    }

    /**
     * Authenticate without using or replacing the operator identity.
     *
     * @param  Request  $request  Customer credentials.
     * @return RedirectResponse
     */
    public function authenticate(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:254'], 'password' => ['required', 'string', 'max:256']]);
        $data['email'] = strtolower($data['email']);
        $guard = Auth::guard('customer');
        $provider = $guard->getProvider();
        $user = $provider->retrieveByCredentials($data);
        if (! $user || ! $provider->validateCredentials($user, $data)) {
            return back()->withErrors(['email' => 'The supplied credentials could not be verified.'])->onlyInput('email');
        }
        $guard->logout();
        $request->session()->regenerate();
        $request->session()->forget(['customer_mfa_pending', 'customer_mfa_proof', 'customer_mfa_manage_until', 'customer_password_version']);
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put('customer_mfa_pending', [
                'id' => $user->getKey(),
                'password_version' => hash_hmac('sha256', $user->password, config('app.key')),
                'secret_proof' => $user->mfaSessionProof(),
                'expires' => time() + 300,
            ]);

            return redirect()->route('customer.mfa.challenge');
        }
        $guard->login($user);
        $this->rememberPasswordVersion($request);

        return app(CustomerInvitationReturn::class)->redirect($request, $user)
            ?? redirect()->route('customer.organizations.index');
    }

    /**
     * Sign out only the customer guard.
     *
     * @param  Request  $request  Customer session.
     * @return RedirectResponse
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('customer')->logout();
        $request->session()->forget(['customer_password_version', 'customer_mfa_pending', 'customer_mfa_proof', 'customer_mfa_manage_until']);
        $request->session()->regenerateToken();

        return redirect()->route('customer.login');
    }

    /**
     * Show registration only when the operator permits it.
     *
     * @return View
     */
    public function register(): View
    {
        abort_unless(app(CustomerSettings::class)->values()['self_registration'], 404);

        return view('aeris::customer.auth', ['form' => 'register']);
    }

    /**
     * Create an unverified customer and send a signed verification link.
     *
     * @param  Request  $request  Registration input.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        abort_unless(app(CustomerSettings::class)->values()['self_registration'], 404);
        $request->merge(['email' => strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email:rfc', 'max:254', Rule::unique('portal_users', 'email')],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed'],
        ]);
        $user = PortalUser::create($data);
        Auth::guard('customer')->login($user);
        $request->session()->regenerate();
        $this->rememberPasswordVersion($request);

        return $this->sendVerification($user)
            ? redirect()->route('customer.verification.notice')->with('status', 'Check your email for the verification link.')
            : redirect()->route('customer.verification.notice')->withErrors(['email' => 'Verification email could not be sent. Please retry.']);
    }

    /**
     * Show verification instructions for a signed-in customer.
     *
     * @param  Request  $request  Customer session.
     * @return View|RedirectResponse
     */
    public function verificationNotice(Request $request): View|RedirectResponse
    {
        $user = $request->user('customer');
        if (! $user) {
            return redirect()->route('customer.login');
        }

        return $user->email_verified_at ? redirect()->route('customer.organizations.index') : view('aeris::customer.auth', ['form' => 'verify']);
    }

    /**
     * Resend a short-lived verification link.
     *
     * @param  Request  $request  Customer session.
     * @return RedirectResponse
     */
    public function resendVerification(Request $request): RedirectResponse
    {
        $user = $request->user('customer');
        abort_unless($user, 401);
        if ($user->email_verified_at) {
            return redirect()->route('customer.organizations.index');
        }

        return $this->sendVerification($user)
            ? back()->with('status', 'Verification email sent.')
            : back()->withErrors(['email' => 'Verification email could not be sent. Please retry.']);
    }

    /**
     * Verify the signed-in customer against the signed link.
     *
     * @param  Request  $request  Signed request.
     * @param  int  $user  Customer identifier.
     * @param  string  $hash  Email fingerprint.
     * @return RedirectResponse
     */
    public function verify(Request $request, int $user, string $hash): RedirectResponse
    {
        $customer = $request->user('customer');
        if (! $customer) {
            return redirect()->route('customer.login')->withErrors(['email' => 'Sign in and open your verification link again.']);
        }
        abort_unless($customer->id === $user && hash_equals(sha1($customer->email), $hash), 403);
        $customer->forceFill(['email_verified_at' => $customer->email_verified_at ?? now()])->saveOrFail();

        return redirect()->route('customer.organizations.index')->with('status', 'Email verified.');
    }

    /**
     * Show the reset request form.
     *
     * @return View
     */
    public function forgot(): View
    {
        return view('aeris::customer.auth', ['form' => 'forgot']);
    }

    /**
     * Request a reset without revealing whether the address exists.
     *
     * @param  Request  $request  Email address.
     * @return RedirectResponse
     */
    public function sendReset(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:254']]);
        try {
            Password::broker('customers')->sendResetLink(['email' => strtolower($data['email'])]);
        } catch (Throwable) {
            Log::warning('Customer password reset email could not be sent.');

            return back()->withErrors(['email' => 'The reset email could not be sent. Please try again later.']);
        }

        return back()->with('status', 'If an account exists, a reset link has been sent.');
    }

    /**
     * Show the reset form without exposing the token to external referrers.
     *
     * @param  Request  $request  Link request.
     * @param  string  $token  Broker token.
     * @return Response
     */
    public function resetForm(Request $request, string $token): Response
    {
        return response()->view('aeris::customer.auth', ['form' => 'reset', 'token' => $token, 'email' => $request->query('email')])
            ->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    /**
     * Consume a customer reset token and rotate the password.
     *
     * @param  Request  $request  Reset credentials.
     * @return RedirectResponse
     */
    public function reset(Request $request): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'string'], 'email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed']]);
        $data['email'] = strtolower($data['email']);
        $status = Password::broker('customers')->reset($data, function (PortalUser $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->saveOrFail();
            event(new PasswordReset($user));
        });
        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => 'This reset link is invalid or expired.']);
        }

        return redirect()->route('customer.login')->with('status', 'Password reset. Sign in with your new password.');
    }

    /**
     * Store a keyed password fingerprint to revoke sessions after password resets.
     *
     * @param  Request  $request  Newly authenticated session.
     * @return void
     */
    private function rememberPasswordVersion(Request $request): void
    {
        $request->session()->put('customer_password_version', hash_hmac('sha256', $request->user('customer')->password, config('app.key')));
    }

    /**
     * Send a temporary, address-bound verification URL.
     *
     * @param  PortalUser  $user  Customer recipient.
     * @return bool Whether mail was accepted by the transport.
     */
    private function sendVerification(PortalUser $user): bool
    {
        $url = URL::temporarySignedRoute('customer.verification.verify', now()->addHour(), ['user' => $user->id, 'hash' => sha1($user->email)]);
        try {
            app(CustomerMail::class)->raw("Verify your customer account:\n\n".$url, fn ($message) => $message->to($user->email)->subject('Verify your customer account'));

            return true;
        } catch (Throwable) {
            Log::warning('Customer verification email could not be sent.');

            return false;
        }
    }
}
