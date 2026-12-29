<?php

namespace MM\Aeris\Api\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use MM\Aeris\Api\Models\ApiToken;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePortalApi
{
    /**
     * Authenticate a portal API Bearer token without creating a session.
     *
     * @param  Request  $request  The API request.
     * @param  Closure  $next  Next middleware.
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');
        $secret = $request->bearerToken();
        $token = is_string($secret) && preg_match('/\Aaeris_[a-f0-9]{64}\z/', $secret)
            ? ApiToken::query()->where('token_hash', hash('sha256', $secret))->first() : null;
        if ($token === null) {
            return response()->json(['message' => 'A valid Bearer token is required.'], 401)
                ->header('WWW-Authenticate', 'Bearer')->header('Cache-Control', 'no-store');
        }
        $organization = $request->route('organization');
        $user = $request->route('user');
        abort_if(($organization !== null && ! Str::isUlid($organization))
            || ($user !== null && filter_var($user, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false), 404);
        $request->attributes->set(ApiToken::class, $token);
        $token->forceFill(['last_used_at' => now()])->saveQuietly();

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
