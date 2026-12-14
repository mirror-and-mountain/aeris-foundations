<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use MM\Aeris\Support\Copy;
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
     * @return array{hostname: string, status: string, certificate: string, origin: string|null, validation: list<array{type: string, name: string, value: string}>}
     */
    public function hostname(string $id, ?string $zoneId = null): array
    {
        $zone = $this->api->identifier($zoneId ?? $this->api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i');
        $id = $this->api->identifier($id, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        $result = $this->api->request('GET', "/zones/$zone/custom_hostnames/$id");
        if (($result['id'] ?? null) !== $id || ! is_string($result['hostname'] ?? null)
            || ! is_string($result['status'] ?? null) || ! is_string($result['ssl']['status'] ?? null)) {
            throw new RuntimeException(Copy::text('messages.cloudflare.status.cloudflare-returned-an-invalid-custom-hostname-response'));
        }

        $validation = [];
        $ownership = $result['ownership_verification'] ?? null;
        if ($ownership !== null) {
            if (! is_array($ownership) || ($ownership['type'] ?? null) !== 'txt'
                || ! is_string($ownership['name'] ?? null) || ! is_string($ownership['value'] ?? null)) {
                throw new RuntimeException(Copy::text('messages.cloudflare.status.cloudflare-returned-invalid-hostname-ownership-validation'));
            }
            $validation[] = ['type' => 'TXT', 'name' => $ownership['name'], 'value' => $ownership['value']];
        }
        $records = $result['ssl']['validation_records'] ?? [];
        if (! is_array($records)) {
            throw new RuntimeException(Copy::text('messages.cloudflare.status.cloudflare-returned-invalid-certificate-validation-records'));
        }
        foreach ($records as $record) {
            if (! is_array($record) || ! is_string($record['txt_name'] ?? null) || ! is_string($record['txt_value'] ?? null)) {
                throw new RuntimeException(Copy::text('messages.cloudflare.status.cloudflare-returned-an-unsupported-certificate-validation-record'));
            }
            $validation[] = ['type' => 'TXT', 'name' => $record['txt_name'], 'value' => $record['txt_value']];
        }

        if (isset($result['custom_origin_server']) && ! is_string($result['custom_origin_server'])) {
            throw new RuntimeException(Copy::text('messages.cloudflare.status.cloudflare-returned-an-invalid-custom-origin'));
        }

        return ['hostname' => $result['hostname'], 'status' => $result['status'], 'certificate' => $result['ssl']['status'],
            'origin' => $result['custom_origin_server'] ?? null, 'validation' => $validation];
    }

    /**
     * Read tunnel status without exposing the tunnel token.
     *
     * @param  string  $id
     * @param  string|null  $accountId
     * @return array{name: string, status: string, deleted: bool}
     */
    public function tunnel(string $id, ?string $accountId = null): array
    {
        $account = $this->api->identifier($accountId ?? $this->api->setting('account_id'), '/\A[a-f0-9]{32}\z/i');
        $id = $this->api->identifier($id, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        $result = $this->api->request('GET', "/accounts/$account/cfd_tunnel/$id");
        if (($result['id'] ?? null) !== $id || ! is_string($result['name'] ?? null) || ! is_string($result['status'] ?? null)) {
            throw new RuntimeException(Copy::text('messages.cloudflare.status.cloudflare-returned-an-invalid-tunnel-response'));
        }

        return ['name' => $result['name'], 'status' => $result['status'], 'deleted' => ! empty($result['deleted_at'])];
    }
}
