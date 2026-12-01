<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class PortalAccess
{
    /**
     * Enforce local-only access or an explicitly configured hosted HTTPS origin.
     *
     * @param  Request  $request  The incoming portal request.
     * @param  Closure  $next  The next middleware.
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $mode = config('aeris.access_mode');
        if ($mode === 'hosted') {
            $origin = parse_url((string) config('app.url'));
            if (! is_array($origin) || ($origin['scheme'] ?? null) !== 'https' || empty($origin['host'])
                || isset($origin['user']) || isset($origin['pass']) || isset($origin['query']) || isset($origin['fragment'])
                || ! in_array($origin['path'] ?? '', ['', '/'], true)
                || config('app.debug') || config('session.secure') !== true || config('session.http_only') !== true) {
                throw new RuntimeException('Hosted portal access requires an HTTPS APP_URL origin, APP_DEBUG=false, SESSION_SECURE_COOKIE=true and SESSION_HTTP_ONLY=true.');
            }
            abort_unless($request->isSecure() && strtolower($request->getHost()) === strtolower($origin['host'])
                && $request->getPort() === ($origin['port'] ?? 443), 403, 'Use the configured HTTPS portal origin.');

            return $next($request);
        }
        if ($mode !== 'local') {
            throw new RuntimeException('AERIS_ACCESS_MODE must be local or hosted.');
        }
        $workerHost = parse_url((string) config('services.aeris_worker.url'), PHP_URL_HOST);
        abort_unless(
            config('services.aeris_worker.local_portal_enabled') === true
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]', '::1'], true)
            && in_array($workerHost, ['localhost', '127.0.0.1', '[::1]', '::1'], true),
            403,
            'Local portal access requires localhost and a local worker.',
        );

        return $next($request);
    }
}
