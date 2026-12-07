<?php

namespace MM\Aeris\Workers\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NoWorkerBundleCache
{
    /**
     * Prevent intermediary and browser caching of build/download responses.
     *
     * @param  Request  $request  Management request.
     * @param  Closure  $next  Next middleware.
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store, no-cache, must-revalidate');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }
}
