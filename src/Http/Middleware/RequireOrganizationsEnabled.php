<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use MM\Aeris\Models\PortalSetting;
use Symfony\Component\HttpFoundation\Response;

class RequireOrganizationsEnabled
{
    /**
     * Restrict organization management when the feature is disabled.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(PortalSetting::current()->organizationsEnabled(), 404);

        return $next($request);
    }
}
