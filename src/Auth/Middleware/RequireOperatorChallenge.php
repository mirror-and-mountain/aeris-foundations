<?php

namespace MM\Aeris\Auth\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireOperatorChallenge
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();
        $id = $session->get('login.id');
        if ($id === null || (string) $id !== (string) $session->get('aeris_operator_challenge_id', '')) {
            $session->forget(['login.id', 'login.remember', 'aeris_operator_challenge_id']);

            return $request->expectsJson()
                ? response()->json(['message' => 'Please sign in again.'], 401)
                : redirect()->route('login');
        }

        return $next($request);
    }
}
