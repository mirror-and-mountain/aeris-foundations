<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\CloudflareHostname;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\User;
use RuntimeException;

class CloudflareHostnameManager
{
    /**
     * Create the service with its dependencies.
     *
     * @param  CloudflareApi  $api
     * @param  DomainDns  $dns
     * @param  OrganizationAccess  $access
     * @param  CloudflareRouting  $routing
     * @return void
     */
    public function __construct(private CloudflareApi $api, private DomainDns $dns, private OrganizationAccess $access, private CloudflareRouting $routing) {}

    /**
     * Prepare an organization's verified hostname for a specific site environment.
     *
     * @param  int  $organizationId  The authorized organization.
     * @param  int  $domainId  The verified domain.
     * @param  int  $environmentId  The environment selected by the organization.
     * @param  User|null  $actor  The organization administrator, or an authorized operator.
     * @return void
     */
    public function prepare(int $organizationId, int $domainId, int $environmentId, ?User $actor): void
    {
        if (! $this->api->automaticDomains()) {
            throw ValidationException::withMessages(['domain' => 'Enable automatic Cloudflare domains before preparing a custom hostname.']);
        }
        $zone = $this->api->identifier($this->api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i');
        $this->api->token(true);
        [$claim, $environment, $target] = DB::transaction(function () use ($organizationId, $domainId, $environmentId, $actor, $zone): array {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $domain = $organization->domains()->findOrFail($domainId);
            if ($domain->verified_at === null || $domain->verified_hostname !== $domain->hostname) {
                throw ValidationException::withMessages(['domain' => 'Verify this domain before preparing its Cloudflare hostname.']);
            }
            $environment = SiteEnvironment::whereHas('site', fn ($query) => $query->where('organization_id', $organizationId))
                ->findOrFail($environmentId);
            $target = CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'site')
                ->where('state', 'configured')->whereHas('deployment', fn ($query) => $query
                ->where('worker_connection_id', $environment->worker_connection_id)->where('zone_id', $zone))->first();
            if ($target === null) {
                throw ValidationException::withMessages(['environment' => 'Choose an environment with a configured Cloudflare vanity route.']);
            }

            return [$domain, $environment, $target];
        });
        try {
            $records = $this->dns->txtRecords('_aeris-verification.'.$claim->hostname);
        } catch (RuntimeException $exception) {
            throw new CloudflareOperationException($exception->getMessage(), previous: $exception);
        }
        if (! in_array('aeris-domain-verification='.$claim->verification_token, $records, true)) {
            throw ValidationException::withMessages(['domain' => 'The domain ownership TXT challenge is no longer visible.']);
        }
        $record = DB::transaction(function () use ($organizationId, $domainId, $environmentId, $actor, $claim, $target, $zone): CloudflareHostname {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            $environment = SiteEnvironment::whereHas('site', fn ($query) => $query->where('organization_id', $organizationId))
                ->lockForUpdate()->findOrFail($environmentId);
            abort_unless($domain->verified_at !== null && $domain->verified_hostname === $domain->hostname
                && $domain->hostname === $claim->hostname && hash_equals($domain->verification_token, $claim->verification_token), 409);
            $currentTarget = CloudflareRoute::lockForUpdate()->findOrFail($target->id);
            abort_unless($currentTarget->site_environment_id === $environment->id && $currentTarget->kind === 'site'
                && $currentTarget->state === 'configured' && $currentTarget->hostname === $target->hostname, 409);
            $existing = $domain->cloudflareHostname()->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->state !== 'preparing' || $existing->site_environment_id !== $environment->id
                    || $existing->target_hostname !== $target->hostname || $existing->zone_id !== $zone) {
                    throw ValidationException::withMessages(['domain' => 'A Cloudflare hostname or unresolved reservation already exists for this domain.']);
                }

                return $existing;
            }

            return $domain->cloudflareHostname()->create([
                'zone_id' => $zone, 'request_key' => (string) Str::uuid(), 'state' => 'preparing',
                'site_environment_id' => $environment->id, 'target_hostname' => $target->hostname,
            ]);
        });
        $route = $this->routing->reserveCustomHost($environment->fresh(), $claim->hostname);
        $this->routing->reconcileCustomHost($route);
        $claimed = DB::transaction(function () use ($organizationId, $domainId, $actor, $claim, $record): int {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            if ($domain->verified_at === null || $domain->verified_hostname !== $claim->hostname
                || $domain->hostname !== $claim->hostname || ! hash_equals($domain->verification_token, $claim->verification_token)) {
                throw new CloudflareOperationException('Domain ownership changed while preparing ingress. Inspect the retained reservation.');
            }

            return CloudflareHostname::whereKey($record->id)->where('state', 'preparing')->update(['state' => 'creating']);
        });
        if ($claimed !== 1) {
            throw new CloudflareOperationException('Another request is preparing this custom hostname; inspect its reservation.');
        }
        $result = $this->api->request('POST', "/zones/$zone/custom_hostnames", [
            'hostname' => $claim->hostname, 'custom_origin_server' => $target->hostname,
            'ssl' => ['method' => 'txt', 'type' => 'dv'],
        ], true);
        $id = $this->api->identifier($result['id'] ?? null, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        if (($result['hostname'] ?? null) !== $claim->hostname || ($result['custom_origin_server'] ?? null) !== $target->hostname) {
            throw new CloudflareOperationException('Cloudflare returned an unexpected hostname. Inspect Cloudflare before retrying.');
        }
        $updated = CloudflareHostname::whereKey($record->id)->where('request_key', $record->request_key)
            ->where('state', 'creating')->update(['remote_id' => $id, 'state' => 'recorded']);
        if ($updated !== 1) {
            throw new CloudflareOperationException('The original Cloudflare reservation no longer exists. Inspect Cloudflare before retrying.');
        }
    }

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
            if ($record->site_environment_id !== null) {
                $environment = SiteEnvironment::lockForUpdate()->findOrFail($record->site_environment_id);
                abort_if(str_starts_with($environment->worker_action_pending ?? '', 'recovery:'), 409, 'Wait for the site restore or move to finish.');
                if ($environment->url === 'https://'.$domain->hostname || $environment->pending_url === 'https://'.$domain->hostname) {
                    throw ValidationException::withMessages(['domain' => 'Switch the environment to another address and resolve pending changes before deleting this hostname.']);
                }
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
        if ($record->site_environment_id !== null) {
            $route = CloudflareRoute::where('site_environment_id', $record->site_environment_id)
                ->where('hostname', $confirmation)->where('kind', 'custom')->firstOrFail();
            $this->routing->removeCustomHost($route);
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
            $record = $domain->cloudflareHostname()->lockForUpdate()->firstOrFail();
            if ($record->site_environment_id !== null) {
                $environment = SiteEnvironment::lockForUpdate()->findOrFail($record->site_environment_id);
                if ($record->state === 'recorded' || $environment->url === 'https://'.$domain->hostname
                    || $environment->pending_url === 'https://'.$domain->hostname) {
                    throw ValidationException::withMessages(['domain' => 'Delete the Cloudflare hostname after switching the environment to another address and resolving pending changes.']);
                }
                $route = CloudflareRoute::where('site_environment_id', $record->site_environment_id)
                    ->where('hostname', $domain->hostname)->where('kind', 'custom')->first();
                if ($route !== null) {
                    $this->routing->removeCustomHost($route);
                }
            }
            $record->deleteOrFail();
        });
    }
}
