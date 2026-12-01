<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RedirectUserIfAuthenticated
{
    /**
     * Redirect signed-in users away from the user login flow.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        return Auth::guard('web')->check() ? redirect()->route('user.home') : $next($request);
    }
}
