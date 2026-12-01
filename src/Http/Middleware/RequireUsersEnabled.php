<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use MM\Aeris\Models\PortalSetting;
use Symfony\Component\HttpFoundation\Response;

class RequireUsersEnabled
{
    /**
     * Keep user routes unavailable when user or organization features are disabled.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(PortalSetting::current()->usersEnabled(), 404);

        return $next($request);
    }
}
