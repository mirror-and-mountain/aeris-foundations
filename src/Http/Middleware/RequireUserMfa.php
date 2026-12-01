<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireUserMfa
{
    /**
     * Reject user sessions that did not complete their enrolled MFA challenge.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        abort_if($user === null, 401);
        if ($user->hasEnabledTwoFactorAuthentication()
            && ! hash_equals($user->mfaSessionProof(), (string) $request->session()->get('user_mfa_proof', ''))) {
            Auth::guard('web')->logout();
            $request->session()->forget(['user_mfa_proof', 'user.password_confirmed_at', 'user.password_intended']);
            $request->session()->regenerate();

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Please sign in again using two-factor authentication.'], 401);
            }

            return redirect()->route('user.login')->withErrors(['email' => 'Please sign in again using two-factor authentication.']);
        }

        return $next($request);
    }
}
