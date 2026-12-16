<?php

namespace MM\Aeris\Api\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Support\Models;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePortalApi
{
    /**
     * Authenticate an independent Bearer principal, never a browser user or session.
     *
     * @param  Request  $request  The stateless API request.
     * @param  Closure  $next  The authorized route pipeline.
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');
        $secret = $request->bearerToken();
        if (! is_string($secret) || ! preg_match('/\Aaeris_[a-f0-9]{64}\z/', $secret)) {
            return response()->json(['message' => 'A valid Bearer token is required.'], 401)
                ->header('WWW-Authenticate', 'Bearer')->header('Cache-Control', 'no-store');
        }
        $token = ApiToken::query()->where('token_hash', hash('sha256', $secret))->first();
        if ($token === null) {
            return response()->json(['message' => 'A valid Bearer token is required.'], 401)
                ->header('WWW-Authenticate', 'Bearer')->header('Cache-Control', 'no-store');
        }
        if ($token->organization_id !== null) {
            abort_unless(Models::organization()::query()->whereKey($token->organization_id)->exists(), 403);
        }
        foreach (['user', 'organization', 'worker', 'site', 'environment', 'assignment', 'domain', 'webhook'] as $parameter) {
            $id = $request->route($parameter);
            abort_if($id !== null && (in_array($parameter, ['organization', 'site'], true)
                ? ! Str::isUlid($id)
                : filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false), 404);
        }
        $request->attributes->set(ApiToken::class, $token);
        $token->forceFill(['last_used_at' => now()])->saveQuietly();

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
