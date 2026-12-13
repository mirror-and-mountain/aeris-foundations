<?php

namespace MM\Aeris\CustomerPortal\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CustomerAuthenticated
{
    /**
     * Require a verified customer without falling back to the operator guard.
     *
     * @param  Request  $request  Incoming request.
     * @param  Closure  $next  Next middleware.
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user('customer')) {
            return redirect()->route('customer.login');
        }
        $version = hash_hmac('sha256', $request->user('customer')->password, config('app.key'));
        if (! hash_equals($version, (string) $request->session()->get('customer_password_version'))) {
            auth('customer')->logout();
            $request->session()->forget('customer_password_version');

            return redirect()->route('customer.login');
        }
        if (! $request->user('customer')->email_verified_at) {
            return redirect()->route('customer.verification.notice');
        }

        return $next($request);
    }
}
