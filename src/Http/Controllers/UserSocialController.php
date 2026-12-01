<?php

namespace MM\Aeris\Http\Controllers;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use MM\Aeris\Models\UserSocialAccount;

class UserSocialController extends Controller
{
    /**
     * Start a stateful provider login for an unauthenticated user.
     *
     * @param  Request  $request
     * @param  string  $provider
     * @return RedirectResponse
     */
    public function login(Request $request, string $provider): RedirectResponse
    {
        $this->checkProvider($provider);
        abort_if(Auth::guard('web')->check(), 403);
        $request->session()->put('user.social_intent', ['provider' => $provider, 'mode' => 'login']);

        return Socialite::driver($provider)->redirect();
    }

    /**
     * Start linking an identity to the currently verified user session.
     *
     * @param  Request  $request
     * @param  string  $provider
     * @return RedirectResponse
     */
    public function link(Request $request, string $provider): RedirectResponse
    {
        $this->checkProvider($provider);
        $request->session()->put('user.social_intent', [
            'provider' => $provider, 'mode' => 'link', 'user_id' => $request->user('web')->id,
        ]);

        return Socialite::driver($provider)->redirect();
    }

    /**
     * Complete a state-checked provider login or explicit account link.
     *
     * @param  Request  $request
     * @param  string  $provider
     * @return RedirectResponse
     */
    public function callback(Request $request, string $provider): RedirectResponse
    {
        $this->checkProvider($provider);
        $intent = $request->session()->pull('user.social_intent');
        abort_unless(is_array($intent) && ($intent['provider'] ?? null) === $provider
            && in_array($intent['mode'] ?? null, ['login', 'link'], true), 403);
        $user = Auth::guard('web')->user();
        if ($intent['mode'] === 'link') {
            abort_unless($user !== null && $user->id === ($intent['user_id'] ?? null), 403);
            abort_if($user->hasEnabledTwoFactorAuthentication()
                && ! hash_equals($user->mfaSessionProof(), (string) $request->session()->get('user_mfa_proof', '')), 403);
            abort_if(time() - (int) $request->session()->get('user.password_confirmed_at', 0) > config('auth.password_timeout', 10800), 403);
        } else {
            abort_if($user !== null, 403);
        }
        try {
            $identity = Socialite::driver($provider)->user();
        } catch (InvalidStateException|GuzzleException $exception) {
            return redirect()->route($intent['mode'] === 'link' ? 'user.security' : 'user.login')
                ->withErrors(['social' => 'Social authentication failed. Please try again.']);
        }
        $subject = $identity->getId();
        if (is_int($subject) && $subject > 0) {
            $subject = (string) $subject;
        }
        abort_unless(is_string($subject) && $subject !== '' && strlen($subject) <= 255, 422, 'The identity provider returned an invalid account identifier.');
        if ($intent['mode'] === 'link') {
            if (UserSocialAccount::query()->where('provider', $provider)->where('provider_id', $subject)->exists()
                || $user->socialAccounts()->where('provider', $provider)->exists()) {
                return redirect()->route('user.security')->withErrors(['social' => 'This identity or provider is already linked.']);
            }
            $user->socialAccounts()->create(['provider' => $provider, 'provider_id' => $subject]);

            return redirect()->route('user.security')->with('status', 'Social identity linked.');
        }
        $account = UserSocialAccount::query()->where('provider', $provider)->where('provider_id', $subject)->first();
        if ($account === null) {
            return redirect()->route('user.login')->withErrors(['email' => 'This social identity is not linked to a user account.']);
        }
        $user = $account->user()->firstOrFail();
        $request->session()->forget(['user_mfa_proof', 'user.password_confirmed_at', 'user.password_intended', 'user.fortify_challenge']);
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put('user.fortify_challenge', ['login.id' => $user->id, 'login.remember' => false]);

            return redirect()->route('user.two-factor.login');
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->route('user.home');
    }

    /**
     * Remove a linked identity without affecting password sign-in.
     *
     * @param  Request  $request
     * @param  string  $provider
     * @return RedirectResponse
     */
    public function unlink(Request $request, string $provider): RedirectResponse
    {
        abort_unless(in_array($provider, ['google', 'microsoft', 'github'], true), 404);
        $request->user('web')->socialAccounts()->where('provider', $provider)->delete();

        return redirect()->route('user.security')->with('status', 'Social identity unlinked.');
    }

    /**
     * Require an enabled, fully configured provider with a callback on this portal.
     *
     * @param  string  $provider
     * @return void
     */
    private function checkProvider(string $provider): void
    {
        abort_unless(in_array($provider, ['google', 'microsoft', 'github'], true)
            && config('aeris.social_login_enabled') && config('aeris.social_providers.'.$provider), 404);
        $id = config('services.'.$provider.'.client_id');
        $secret = config('services.'.$provider.'.client_secret');
        $redirect = config('services.'.$provider.'.redirect');
        abort_unless(is_string($id) && $id !== '' && is_string($secret) && $secret !== ''
            && is_string($redirect) && hash_equals(route('user.social.callback', ['provider' => $provider]), $redirect),
            503, 'Configure the provider credentials and the exact callback URL for this portal.');
    }
}
