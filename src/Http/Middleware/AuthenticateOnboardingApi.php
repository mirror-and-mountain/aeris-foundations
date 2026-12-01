<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use MM\Aeris\Models\PortalSetting;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateOnboardingApi
{
    /**
     * Gate the optional onboarding API with its own configured bearer token.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('aeris.access_mode') === 'local' && config('aeris.onboarding_api_enabled') && PortalSetting::current()->usersEnabled(), 404);
        $expected = config('aeris.onboarding_api_token');
        abort_unless(is_string($expected) && strlen($expected) >= 32 && ! preg_match('/[\x00-\x20\x7f]/', $expected),
            503, 'Configure a valid onboarding API token.');
        $provided = $request->bearerToken();
        abort_unless(is_string($provided) && hash_equals(hash('sha256', $expected), hash('sha256', $provided)), 401);

        return $next($request);
    }
}
