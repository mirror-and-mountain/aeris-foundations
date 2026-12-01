<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class UserFortifyContext
{
    /**
     * Isolate Fortify's temporary challenge keys and select the user guard.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();
        $keys = ['login.id', 'login.remember'];
        $management = [];
        foreach ($keys as $key) {
            if ($session->exists($key)) {
                $management[$key] = $session->get($key);
            }
        }
        $user = $session->get('user.fortify_challenge', []);
        abort_unless(is_array($user), 500, 'Invalid user challenge state.');
        $session->forget($keys);
        foreach ($user as $key => $value) {
            if (in_array($key, $keys, true)) {
                $session->put($key, $value);
            }
        }
        $guard = config('fortify.guard');
        $redirect = config('fortify.redirects.login');
        config(['fortify.guard' => 'web', 'fortify.redirects.login' => '/user']);
        try {
            return $next($request);
        } finally {
            $challenge = [];
            foreach ($keys as $key) {
                if ($session->exists($key)) {
                    $challenge[$key] = $session->get($key);
                }
            }
            $session->put('user.fortify_challenge', $challenge);
            $session->forget($keys);
            foreach ($management as $key => $value) {
                $session->put($key, $value);
            }
            config(['fortify.guard' => $guard, 'fortify.redirects.login' => $redirect]);
        }
    }
}
