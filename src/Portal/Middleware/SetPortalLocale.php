<?php

namespace MM\Aeris\Portal\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Traits\Localizable;
use MM\Aeris\Support\PortalLocale;
use Symfony\Component\HttpFoundation\Response;

class SetPortalLocale
{
    use Localizable;

    public function handle(Request $request, Closure $next): Response
    {
        return $this->withLocale(PortalLocale::configured(), fn () => $next($request));
    }
}
