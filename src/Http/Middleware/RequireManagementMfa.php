<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireManagementMfa
{
    /**
     * Require MFA enrollment and an MFA-verified session where applicable.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('management')->user();
        abort_if($user === null, 401);

        if ($user->hasEnabledTwoFactorAuthentication()
            && ! hash_equals($user->mfaSessionProof(), (string) $request->session()->get('management_mfa_proof', ''))) {
            Auth::guard('management')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'Please sign in again using two-factor authentication.']);
        }

        if (config('aeris.management_require_mfa') && ! $user->hasEnabledTwoFactorAuthentication()
            && ! $request->routeIs('management.security', 'management.security.*')) {
            return redirect()->route('management.security');
        }

        return $next($request);
    }
}
