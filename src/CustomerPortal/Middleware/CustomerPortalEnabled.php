<?php

namespace MM\Aeris\CustomerPortal\Middleware;

use Closure;
use Illuminate\Http\Request;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Portal\Models\PortalSetting;
use Symfony\Component\HttpFoundation\Response;

class CustomerPortalEnabled
{
    /**
     * Hide every customer endpoint while the portal feature is disabled.
     *
     * @param  Request  $request  Incoming request.
     * @param  Closure  $next  Next middleware.
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(PortalSetting::current()->customer_portals_enabled, 404);
        $customer = $request->user('customer');
        if ($customer !== null) {
            $current = PortalUser::find($customer->id);
            $version = $current === null ? '' : hash_hmac('sha256', $current->password, config('app.key'));
            if ($current === null || ! hash_equals($version, (string) $request->session()->get('customer_password_version'))) {
                auth('customer')->logout();
                $request->session()->forget('customer_password_version');
            } else {
                auth('customer')->setUser($current);
            }
        }

        return $next($request);
    }
}
