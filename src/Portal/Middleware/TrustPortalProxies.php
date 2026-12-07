<?php

namespace MM\Aeris\Portal\Middleware;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TrustPortalProxies extends TrustProxies
{
    protected $headers = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT;

    /**
     * Trust only explicitly configured proxy IP addresses or CIDR networks.
     *
     * @return array<int, string>
     */
    protected function proxies(): array
    {
        $proxies = config('aeris.trusted_proxies', []);
        foreach ($proxies as $proxy) {
            $parts = explode('/', $proxy);
            $ip = $parts[0];
            $bits = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : 32;
            if (count($parts) > 2 || ! filter_var($ip, FILTER_VALIDATE_IP)
                || (isset($parts[1]) && (! ctype_digit($parts[1]) || (int) $parts[1] < 1 || (int) $parts[1] > $bits))) {
                throw new InvalidArgumentException('AERIS_TRUSTED_PROXIES must contain explicit IP addresses or non-catch-all CIDR networks.');
            }
        }

        return $proxies;
    }
}
