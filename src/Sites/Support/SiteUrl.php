<?php

namespace MM\Aeris\Sites\Support;

class SiteUrl
{
    /**
     * Accept a worker-local URL or a credential-free public HTTPS origin.
     *
     * @param  mixed  $url  The worker-reported WordPress URL.
     * @param  int  $port  The site's immutable worker port.
     * @return bool Whether the URL can be stored and offered as a browser link.
     */
    public static function valid(mixed $url, int $port): bool
    {
        if (! is_string($url)) {
            return false;
        }
        if ($url === 'http://localhost:'.$port) {
            return true;
        }
        $host = str_starts_with($url, 'https://') ? substr($url, 8) : '';

        return strlen($host) <= 253
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $host) === 1
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }
}
