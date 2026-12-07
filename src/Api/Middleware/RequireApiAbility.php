<?php

namespace MM\Aeris\Api\Middleware;

use Closure;
use Illuminate\Http\Request;
use MM\Aeris\Api\Models\ApiToken;
use Symfony\Component\HttpFoundation\Response;

class RequireApiAbility
{
    /**
     * Require an explicit resource permission on the authenticated API principal.
     *
     * @param  Request  $request  The authenticated request.
     * @param  Closure  $next  The scoped route.
     * @param  string  $ability  The required resource permission.
     * @return Response
     */
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $token = $request->attributes->get(ApiToken::class);
        abort_unless($token instanceof ApiToken && $token->allows($ability), 403, 'This token does not allow this operation.');

        return $next($request);
    }
}
