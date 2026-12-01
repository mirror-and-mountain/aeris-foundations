<?php

namespace MM\Aeris\Services;

use RuntimeException;

class CloudflareStatus
{
    /**
     * Create the service with its dependencies.
     *
     * @param  CloudflareApi  $api
     * @return void
     */
    public function __construct(private CloudflareApi $api) {}

    /**
     * Read custom-hostname and certificate status without asserting routing readiness.
     *
     * @param  string  $id
     * @param  string|null  $zoneId
     * @return array{hostname: string, status: string, certificate: string}
     */
    public function hostname(string $id, ?string $zoneId = null): array
    {
        $zone = $this->api->identifier($zoneId ?? $this->api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i');
        $id = $this->api->identifier($id, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        $result = $this->api->request('GET', "/zones/$zone/custom_hostnames/$id");
        if (($result['id'] ?? null) !== $id || ! is_string($result['hostname'] ?? null)
            || ! is_string($result['status'] ?? null) || ! is_string($result['ssl']['status'] ?? null)) {
            throw new RuntimeException('Cloudflare returned an invalid custom-hostname response.');
        }

        return ['hostname' => $result['hostname'], 'status' => $result['status'], 'certificate' => $result['ssl']['status']];
    }

    /**
     * Read tunnel status without exposing the tunnel token.
     *
     * @param  string  $id
     * @param  string|null  $accountId
     * @return array{name: string, status: string}
     */
    public function tunnel(string $id, ?string $accountId = null): array
    {
        $account = $this->api->identifier($accountId ?? $this->api->setting('account_id'), '/\A[a-f0-9]{32}\z/i');
        $id = $this->api->identifier($id, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        $result = $this->api->request('GET', "/accounts/$account/cfd_tunnel/$id");
        if (($result['id'] ?? null) !== $id || ! is_string($result['name'] ?? null) || ! is_string($result['status'] ?? null)) {
            throw new RuntimeException('Cloudflare returned an invalid tunnel response.');
        }

        return ['name' => $result['name'], 'status' => $result['status']];
    }
}
