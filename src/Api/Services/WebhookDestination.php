<?php

namespace MM\Aeris\Api\Services;

use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;

class WebhookDestination
{
    /**
     * Resolve and pin a permitted destination before every individual HTTP attempt.
     *
     * @param  string  $url  The configured callback URL.
     * @return array<string, mixed> Guzzle options that disable redirects, proxies and DNS rebinding.
     */
    public function options(string $url): array
    {
        if (! extension_loaded('curl') || ! function_exists('curl_exec')) {
            throw new RuntimeException('Webhook delivery requires the PHP cURL extension.');
        }
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Enter a valid webhook URL.');
        }
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (! in_array($scheme, ['http', 'https'], true) || $host === ''
            || preg_match('/[%\\\\\s]/', $host) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('Webhook URLs must use HTTP or HTTPS without credentials, query strings or fragments.');
        }
        if (! filter_var($host, FILTER_VALIDATE_IP) && (str_ends_with($host, '.')
            || preg_match('/\A(?:0x[a-f0-9]+|[0-9]+)(?:\.(?:0x[a-f0-9]+|[0-9]+))*\z/i', $host))) {
            throw new RuntimeException('Use a canonical IP address or a hostname without a trailing dot.');
        }
        $local = false;
        if (config('aeris.access_mode') === 'local') {
            foreach (config('aeris.webhook_local_origins', []) as $allowed) {
                $allowed = parse_url(trim($allowed));
                if (! is_array($allowed) || ! isset($allowed['scheme'], $allowed['host'])
                    || ! in_array(strtolower($allowed['scheme']), ['http', 'https'], true)
                    || ! in_array($allowed['path'] ?? '', ['', '/'], true)
                    || isset($allowed['user']) || isset($allowed['pass']) || isset($allowed['query']) || isset($allowed['fragment'])) {
                    throw new RuntimeException('AERIS_WEBHOOK_LOCAL_ORIGINS must contain only HTTP or HTTPS origins, including any non-default port.');
                }
                $local = $local || (strtolower($allowed['scheme']) === $scheme
                    && strtolower(trim($allowed['host'], '[]')) === $host
                    && ($allowed['port'] ?? ($scheme === 'https' ? 443 : 80)) === $port);
            }
        }
        if ($scheme !== 'https' && ! $local) {
            throw new RuntimeException('Webhooks require public HTTPS. Local HTTP receivers require an explicitly allowlisted origin in local portal mode.');
        }
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->addresses($host);
        if ($addresses === []) {
            throw new RuntimeException('The webhook hostname did not resolve to an IP address.');
        }
        foreach ($addresses as $address) {
            $private = IpUtils::checkIp($address, ['10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
                '172.16.0.0/12', '192.168.0.0/16', '::1/128', 'fc00::/7']);
            if (! $this->publicAddress($address) && ! ($local && $private)) {
                throw new RuntimeException('The webhook hostname resolves to a private, reserved or unsafe address.');
            }
        }
        $ip = str_contains($addresses[0], ':') ? '['.$addresses[0].']' : $addresses[0];

        $curl = [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true, CURLOPT_NOPROXY => '*'];
        if (! filter_var($host, FILTER_VALIDATE_IP)) {
            $curl[CURLOPT_RESOLVE] = [$host.':'.$port.':'.$ip];
        }

        return ['allow_redirects' => false, 'proxy' => '', 'verify' => true, 'curl' => $curl];
    }

    /**
     * Resolve both address families without trusting a later transport DNS lookup.
     *
     * @param  string  $host  The validated hostname.
     * @return list<string>
     */
    protected function addresses(string $host): array
    {
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        if ($records === false) {
            throw new RuntimeException('Webhook DNS resolution failed.');
        }

        return array_values(array_unique(array_filter(array_map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null, $records))));
    }

    /**
     * Exclude special-use networks, transition mechanisms and non-global IPv6 ranges.
     *
     * @param  string  $address  One resolved address.
     * @return bool
     */
    private function publicAddress(string $address): bool
    {
        if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (str_contains($address, ':')) {
            return IpUtils::checkIp($address, '2000::/3')
                && ! IpUtils::checkIp($address, ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20']);
        }

        return ! IpUtils::checkIp($address, ['100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24',
            '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4']);
    }
}
