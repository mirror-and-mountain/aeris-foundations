<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\CloudflareHostname;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Models\Site;
use RuntimeException;

class CloudflareHostnameManager
{
    /**
     * Create the service with its dependencies.
     *
     * @param  CloudflareApi  $api
     * @param  DomainDns  $dns
     * @param  OrganizationAccess  $access
     * @return void
     */
    public function __construct(private CloudflareApi $api, private DomainDns $dns, private OrganizationAccess $access) {}

    /**
     * Reserve a verified hostname and request a Cloudflare for SaaS resource.
     *
     * @param  int  $organizationId
     * @param  int  $domainId
     * @return void
     */
    public function create(int $organizationId, int $domainId): void
    {
        $zone = $this->api->identifier($this->api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i');
        $this->api->token(true);
        $claim = DB::transaction(function () use ($organizationId, $domainId): OrganizationDomain {
            $organization = $this->access->lockForManagement($organizationId, null);
            $domain = $organization->domains()->findOrFail($domainId);
            if ($domain->verified_at === null) {
                throw ValidationException::withMessages(['domain' => 'The user must verify domain ownership first.']);
            }

            return $domain;
        });
        $expected = 'aeris-domain-verification='.$claim->verification_token;
        try {
            $records = $this->dns->txtRecords('_aeris-verification.'.$claim->hostname);
        } catch (RuntimeException $exception) {
            throw new CloudflareOperationException($exception->getMessage(), previous: $exception);
        }
        if (! in_array($expected, $records, true)) {
            throw ValidationException::withMessages(['domain' => 'The domain ownership TXT challenge is no longer visible.']);
        }
        $record = DB::transaction(function () use ($organizationId, $domainId, $claim, $zone): CloudflareHostname {
            $organization = $this->access->lockForManagement($organizationId, null);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            abort_unless($domain->verified_at !== null && $domain->hostname === $claim->hostname
                && hash_equals($domain->verification_token, $claim->verification_token), 409);
            if ($domain->cloudflareHostname()->exists()) {
                throw ValidationException::withMessages(['domain' => 'A Cloudflare resource or unresolved reservation already exists for this domain.']);
            }
            if (Site::where('organization_domain_id', $domain->id)
                ->whereHas('developmentEnvironment', fn ($query) => $query->where('worker_deletion_pending', true))->exists()) {
                throw ValidationException::withMessages(['domain' => 'Resolve the site deletion before creating a Cloudflare hostname.']);
            }

            return $domain->cloudflareHostname()->create([
                'zone_id' => $zone,
                'request_key' => (string) Str::uuid(),
                'state' => 'creating',
            ]);
        });
        $result = $this->api->request('POST', "/zones/$zone/custom_hostnames", [
            'hostname' => $claim->hostname,
            'ssl' => ['method' => 'txt', 'type' => 'dv'],
            'custom_metadata' => ['aeris_request_id' => $record->request_key],
        ], true);
        $id = $this->api->identifier($result['id'] ?? null, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        if (($result['hostname'] ?? null) !== $claim->hostname) {
            throw new CloudflareOperationException('Cloudflare returned an unexpected hostname. Inspect Cloudflare before retrying.');
        }
        DB::transaction(function () use ($organizationId, $domainId, $record, $id): void {
            $organization = $this->access->lockForManagement($organizationId, null);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            $current = $domain->cloudflareHostname()->lockForUpdate()->first();
            if (! $current || $current->id !== $record->id || $current->request_key !== $record->request_key || $current->state !== 'creating') {
                throw new CloudflareOperationException('The original Cloudflare reservation no longer exists. Inspect Cloudflare before retrying.');
            }
            $current->remote_id = $id;
            $current->state = 'recorded';
            $current->saveOrFail();
        });
    }

    /**
     * Delete a known Cloudflare resource while retaining uncertain outcomes.
     *
     * @param  int  $organizationId
     * @param  int  $domainId
     * @param  string  $confirmation
     * @return void
     */
    public function delete(int $organizationId, int $domainId, string $confirmation): void
    {
        $this->api->token(true);
        $record = DB::transaction(function () use ($organizationId, $domainId, $confirmation): CloudflareHostname {
            $organization = $this->access->lockForManagement($organizationId, null);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            if ($domain->hostname !== $confirmation) {
                throw ValidationException::withMessages(['confirmation' => 'Enter the domain name to confirm the Cloudflare deletion.']);
            }
            $record = $domain->cloudflareHostname()->lockForUpdate()->firstOrFail();
            if ($record->state !== 'recorded' || $record->remote_id === null) {
                throw ValidationException::withMessages(['domain' => 'This Cloudflare resource has an unresolved operation; inspect it before taking further action.']);
            }
            $record->state = 'deleting';
            $record->saveOrFail();

            return $record;
        });
        $zone = $this->api->identifier($record->zone_id, '/\A[a-f0-9]{32}\z/i');
        $id = $this->api->identifier($record->remote_id, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        $result = $this->api->request('DELETE', "/zones/$zone/custom_hostnames/$id", write: true);
        if (($result['id'] ?? null) !== $id) {
            throw new CloudflareOperationException('Cloudflare returned an unexpected deletion response. Inspect Cloudflare before retrying.');
        }
        DB::transaction(function () use ($organizationId, $domainId, $record): void {
            $organization = $this->access->lockForManagement($organizationId, null);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            $current = $domain->cloudflareHostname()->lockForUpdate()->first();
            if (! $current || $current->id !== $record->id || $current->state !== 'deleting') {
                throw new CloudflareOperationException('The original Cloudflare reservation no longer exists. Inspect Cloudflare before retrying.');
            }
            $current->deleteOrFail();
        });
    }

    /**
     * Forget a reservation only after an operator has inspected Cloudflare.
     *
     * @param  int  $organizationId
     * @param  int  $domainId
     * @param  string  $confirmation
     * @return void
     */
    public function release(int $organizationId, int $domainId, string $confirmation): void
    {
        DB::transaction(function () use ($organizationId, $domainId, $confirmation): void {
            $organization = $this->access->lockForManagement($organizationId, null);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            if ($domain->hostname !== $confirmation) {
                throw ValidationException::withMessages(['confirmation' => 'Enter the domain name to release the reservation.']);
            }
            $domain->cloudflareHostname()->lockForUpdate()->firstOrFail()->deleteOrFail();
        });
    }
}
