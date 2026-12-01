<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireUserPassword
{
    /**
     * Require a recent confirmation for the user guard, separate from management.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $confirmed = (int) $request->session()->get('user.password_confirmed_at', 0);
        if (time() - $confirmed > config('auth.password_timeout', 10800)) {
            if ($request->routeIs('user.organizations.create', 'user.organizations.store')) {
                $request->session()->put('user.password_intended', route('user.organizations.create', absolute: false));
            } elseif ($request->routeIs('user.organizations.settings*')) {
                $request->session()->put('user.password_intended', route('user.organizations.settings', $request->route('organization'), false));
            } elseif ($request->routeIs('user.organizations.domains*')) {
                $request->session()->put('user.password_intended', route('user.organizations.domains', $request->route('organization'), false));
            } elseif ($request->routeIs('user.organizations.sites.create', 'user.organizations.sites.store')) {
                $request->session()->put('user.password_intended', route('user.organizations.sites.create', $request->route('organization'), false));
            } elseif ($request->routeIs('user.organizations.sites.*')) {
                $request->session()->put('user.password_intended', route('user.organizations.show', $request->route('organization'), false));
            } elseif ($request->routeIs('user.organizations.*')) {
                $request->session()->put('user.password_intended', route('user.organizations.members', $request->route('organization'), false));
            } else {
                $request->session()->put('user.password_intended', route('user.security', absolute: false));
            }

            return $request->expectsJson()
                ? response()->json(['message' => 'Password confirmation required.'], 423)
                : redirect()->route('user.password.confirm');
        }

        return $next($request);
    }
}
