<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\CloudflareHostname;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteAddressClaim;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\User;
use MM\Aeris\Support\Copy;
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
     * @param  CloudflareStatus  $status  The read-only provider status service.
     * @return void
     */
    public function __construct(private CloudflareApi $api, private DomainDns $dns, private OrganizationAccess $access, private CloudflareRouting $routing, private CloudflareStatus $status) {}

    /**
     * Persist DNS instructions and verify routing and TLS for an exact prepared connection.
     *
     * @param  OrganizationDomain  $domain  The authorized organization domain.
     * @return CloudflareHostname The connection and its most recent readiness result.
     */
    public function check(OrganizationDomain $domain): CloudflareHostname
    {
        $record = $domain->cloudflareHostname()->where('state', 'recorded')->whereNotNull('remote_id')->firstOrFail();
        $record->forceFill(['validated_at' => null])->saveOrFail();
        $result = $this->status->hostname($record->remote_id, $record->zone_id);
        if ($result['hostname'] !== $domain->hostname
            || ($record->target_hostname !== null && $result['origin'] !== $record->target_hostname)) {
            throw new RuntimeException(Copy::text('messages.user-domain-controller.cloudflare-returned-a-different-hostname-or-origin-eae5230'));
        }
        $result['dns_matches'] = false;
        $this->saveCheck($domain, $record, $result);
        $result['dns_matches'] = $record->target_hostname !== null && $this->dns->routesTo($domain->hostname, $record->target_hostname);

        return $this->saveCheck($domain, $record, $result);
    }

    /**
     * Save observations only while the domain and prepared placement remain unchanged.
     *
     * @param  OrganizationDomain  $domain  The authorized domain snapshot.
     * @param  CloudflareHostname  $record  The checked provider resource.
     * @param  array<string, mixed>  $result  Provider status, instructions and DNS outcome.
     * @return CloudflareHostname The current saved connection.
     */
    private function saveCheck(OrganizationDomain $domain, CloudflareHostname $record, array $result): CloudflareHostname
    {
        return DB::transaction(function () use ($domain, $record, $result): CloudflareHostname {
            $claim = OrganizationDomain::lockForUpdate()->findOrFail($domain->id);
            abort_unless($claim->hostname === $domain->hostname, 409);
            $current = CloudflareHostname::lockForUpdate()->findOrFail($record->id);
            abort_unless($current->state === 'recorded' && $current->remote_id === $record->remote_id
                && $current->request_key === $record->request_key && $current->target_hostname === $record->target_hostname
                && $current->site_environment_id === $record->site_environment_id, 409);
            $ready = $claim->verified_at !== null && $claim->verified_hostname === $claim->hostname
                && $result['status'] === 'active' && $result['certificate'] === 'active' && $result['dns_matches'];
            $current->forceFill(['validation' => $result, 'validated_at' => $ready ? now() : null])->saveOrFail();

            return $current;
        });
    }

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
            throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.enable-automatic-cloudflare-domains-before-preparing-a-b089a94')]);
        }
        $zone = $this->api->identifier($this->api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i');
        $this->api->token(true);
        [$claim, $environment, $target] = DB::transaction(function () use ($organizationId, $domainId, $environmentId, $actor, $zone): array {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $domain = $organization->domains()->findOrFail($domainId);
            if ($domain->verified_at === null || $domain->verified_hostname !== $domain->hostname) {
                throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.verify-this-domain-before-preparing-its-cloudflare-1bbf448')]);
            }
            $environment = SiteEnvironment::whereHas('site', fn ($query) => $query->where('organization_id', $organizationId))
                ->lockForUpdate()->findOrFail($environmentId);
            abort_if($environment->worker_deletion_pending || $environment->worker_action_pending !== null, 409);
            $target = CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'site')
                ->where('state', 'configured')->whereHas('deployment', fn ($query) => $query
                ->where('worker_connection_id', $environment->worker_connection_id)->where('zone_id', $zone))->first();
            if ($target === null) {
                throw ValidationException::withMessages(['environment' => Copy::text('messages.cloudflare-hostname-manager.choose-an-environment-with-a-configured-cloudflare-0449edd')]);
            }

            return [$domain, $environment, $target];
        });
        try {
            $records = $this->dns->txtRecords('_aeris-verification.'.$claim->hostname);
        } catch (RuntimeException $exception) {
            throw new CloudflareOperationException($exception->getMessage(), previous: $exception);
        }
        if (! in_array('aeris-domain-verification='.$claim->verification_token, $records, true)) {
            throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.the-domain-ownership-txt-challenge-is-no-b75ba9e')]);
        }
        $record = DB::transaction(function () use ($organizationId, $domainId, $environmentId, $actor, $claim, $target, $zone): CloudflareHostname {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            $environment = SiteEnvironment::whereHas('site', fn ($query) => $query->where('organization_id', $organizationId))
                ->lockForUpdate()->findOrFail($environmentId);
            abort_if($environment->worker_deletion_pending || $environment->worker_action_pending !== null, 409);
            abort_unless($domain->verified_at !== null && $domain->verified_hostname === $domain->hostname
                && $domain->hostname === $claim->hostname && hash_equals($domain->verification_token, $claim->verification_token), 409);
            $currentTarget = CloudflareRoute::lockForUpdate()->findOrFail($target->id);
            abort_unless($currentTarget->site_environment_id === $environment->id && $currentTarget->kind === 'site'
                && $currentTarget->state === 'configured' && $currentTarget->hostname === $target->hostname, 409);
            $existing = $domain->cloudflareHostname()->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->state !== 'preparing' || $existing->site_environment_id !== $environment->id
                    || $existing->target_hostname !== $target->hostname || $existing->zone_id !== $zone) {
                    throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.a-cloudflare-hostname-or-unresolved-reservation-already-c1dd58a')]);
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
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.domain-ownership-changed-while-preparing-ingress-inspect-baf7064'));
            }

            return CloudflareHostname::whereKey($record->id)->where('state', 'preparing')->update(['state' => 'creating']);
        });
        if ($claimed !== 1) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.another-request-is-preparing-this-custom-hostname-8fa4032'));
        }
        $result = $this->api->request('POST', "/zones/$zone/custom_hostnames", [
            'hostname' => $claim->hostname, 'custom_origin_server' => $target->hostname,
            'ssl' => ['method' => 'txt', 'type' => 'dv'],
        ], true);
        $id = $this->api->identifier($result['id'] ?? null, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        if (($result['hostname'] ?? null) !== $claim->hostname || ($result['custom_origin_server'] ?? null) !== $target->hostname) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.cloudflare-returned-an-unexpected-hostname-inspect-cloudflare-03b9c80'));
        }
        $updated = CloudflareHostname::whereKey($record->id)->where('request_key', $record->request_key)
            ->where('state', 'creating')->update(['remote_id' => $id, 'state' => 'recorded']);
        if ($updated !== 1) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-original-cloudflare-reservation-no-longer-exists-8cf396e'));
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
                throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.the-user-must-verify-domain-ownership-first-70b96ce')]);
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
            throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.the-domain-ownership-txt-challenge-is-no-b75ba9e')]);
        }
        $record = DB::transaction(function () use ($organizationId, $domainId, $claim, $zone): CloudflareHostname {
            $organization = $this->access->lockForManagement($organizationId, null);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            abort_unless($domain->verified_at !== null && $domain->hostname === $claim->hostname
                && hash_equals($domain->verification_token, $claim->verification_token), 409);
            if ($domain->cloudflareHostname()->exists()) {
                throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.a-cloudflare-resource-or-unresolved-reservation-already-1a58f94')]);
            }
            if (Site::where('organization_domain_id', $domain->id)
                ->whereHas('rootEnvironment', fn ($query) => $query->where('worker_deletion_pending', true))->exists()) {
                throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.resolve-the-site-deletion-before-creating-a-371d3be')]);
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
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.cloudflare-returned-an-unexpected-hostname-inspect-cloudflare-03b9c80'));
        }
        DB::transaction(function () use ($organizationId, $domainId, $record, $id): void {
            $organization = $this->access->lockForManagement($organizationId, null);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            $current = $domain->cloudflareHostname()->lockForUpdate()->first();
            if (! $current || $current->id !== $record->id || $current->request_key !== $record->request_key || $current->state !== 'creating') {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-original-cloudflare-reservation-no-longer-exists-8cf396e'));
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
     * @param  User|null  $actor  The organization administrator, or an authorized operator.
     * @return void
     */
    public function delete(int $organizationId, int $domainId, string $confirmation, ?User $actor = null): void
    {
        $this->api->token(true);
        $record = DB::transaction(function () use ($organizationId, $domainId, $confirmation, $actor): CloudflareHostname {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            if ($domain->hostname !== $confirmation) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.cloudflare-hostname-manager.enter-the-domain-name-to-confirm-the-d875bd6')]);
            }
            $record = $domain->cloudflareHostname()->lockForUpdate()->firstOrFail();
            if ($record->state !== 'recorded' || $record->remote_id === null) {
                throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.this-cloudflare-resource-has-an-unresolved-operation-e44b912')]);
            }
            if ($record->site_environment_id !== null) {
                $environment = SiteEnvironment::lockForUpdate()->findOrFail($record->site_environment_id);
                abort_if(str_starts_with($environment->worker_action_pending ?? '', 'recovery:'), 409, Copy::text('messages.guards.wait-for-the-site-restore-or-move-49ab1cc'));
                abort_if(str_starts_with($environment->worker_action_pending ?? '', 'cleanup:') || $environment->worker_deletion_pending, 409);
                if ($environment->url === 'https://'.$domain->hostname || $environment->pending_url === 'https://'.$domain->hostname) {
                    throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.switch-the-environment-to-another-address-and-e91eb5c')]);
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
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.cloudflare-returned-an-unexpected-deletion-response-inspect-23dcc45'));
        }
        if ($record->site_environment_id !== null) {
            $route = CloudflareRoute::where('site_environment_id', $record->site_environment_id)
                ->where('hostname', $confirmation)->where('kind', 'custom')->firstOrFail();
            $this->routing->removeCustomHost($route);
        }
        DB::transaction(function () use ($organizationId, $domainId, $record, $actor): void {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $domain = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            $current = $domain->cloudflareHostname()->lockForUpdate()->first();
            if (! $current || $current->id !== $record->id || $current->state !== 'deleting') {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-original-cloudflare-reservation-no-longer-exists-8cf396e'));
            }
            if ($current->site_environment_id !== null) {
                $environment = SiteEnvironment::lockForUpdate()->findOrFail($current->site_environment_id);
                abort_if($environment->url === 'https://'.$domain->hostname || $environment->pending_url === 'https://'.$domain->hostname, 409);
                SiteAddressClaim::where('hostname', $domain->hostname)
                    ->where('site_environment_id', $environment->id)->delete();
            }
            $current->deleteOrFail();
        });
    }

    /**
     * Remove a prepared hostname under an exclusive environment deletion fence.
     *
     * @param  CloudflareHostname  $record  The prepared hostname reservation.
     * @param  string  $fence  The active cleanup reservation.
     * @return void
     */
    public function deleteForEnvironment(CloudflareHostname $record, string $fence): void
    {
        $this->deletePreparedHostname($record, $fence);
    }

    /**
     * Remove a prepared hostname under an approved migration's recovery fence.
     *
     * @param  CloudflareHostname  $record  The prepared source hostname.
     * @param  SiteRecovery  $recovery  The approved migration snapshot.
     * @return void
     */
    public function deleteForMigration(CloudflareHostname $record, SiteRecovery $recovery): void
    {
        DB::transaction(function () use ($record, $recovery): void {
            EnvironmentDeletionCleanup::assertApprovedMigration($recovery);
            $this->deletePreparedHostname($record, 'recovery:'.$recovery->id, $recovery);
        });
    }

    /**
     * Remove a prepared hostname under a verified exclusive operation fence.
     *
     * @param  CloudflareHostname  $record  The prepared hostname reservation.
     * @param  string  $fence  The active operation reservation.
     * @param  SiteRecovery|null  $recovery  The approved migration, if applicable.
     * @return void
     */
    private function deletePreparedHostname(CloudflareHostname $record, string $fence, ?SiteRecovery $recovery = null): void
    {
        $this->api->token(true);
        $record = DB::transaction(function () use ($record, $fence, $recovery): CloudflareHostname {
            $environment = SiteEnvironment::lockForUpdate()->findOrFail($record->site_environment_id);
            $current = CloudflareHostname::lockForUpdate()->findOrFail($record->id);
            if (($recovery === null && ! str_starts_with($fence, 'cleanup:'))
                || ($recovery !== null && ($fence !== 'recovery:'.$recovery->id
                    || ! collect($recovery->environments)->contains(fn ($item) => ($item['environment_id'] ?? null) === $environment->id)))
                || $environment->worker_action_pending !== $fence
                || $environment->worker_deletion_pending || $current->site_environment_id !== $environment->id
                || ! in_array($current->state, ['recorded', 'cleanup_deleting', 'cleanup_ingress'], true) || $current->remote_id === null) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-custom-hostname-has-an-unresolved-operation-7072d33'));
            }
            if ($current->state !== 'cleanup_ingress') {
                $current->update(['state' => 'cleanup_deleting']);
            }

            return $current;
        });
        $domain = $record->domain;
        if ($domain === null || $domain->organization_id !== $record->environment->site->organization_id) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-prepared-hostname-ownership-could-not-be-370084f'));
        }
        $zone = $this->api->identifier($record->zone_id, '/\A[a-f0-9]{32}\z/i');
        $id = $this->api->identifier($record->remote_id, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        $remote = $this->api->request('GET', "/zones/$zone/custom_hostnames", ['hostname' => $domain->hostname, 'per_page' => 100]);
        if (! array_is_list($remote) || count($remote) > 1) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-custom-hostname-lookup-was-ambiguous-inspect-7e8245f'));
        }
        if ($remote !== []) {
            $match = $remote[0];
            if (! is_array($match) || ($match['id'] ?? null) !== $id || ($match['hostname'] ?? null) !== $domain->hostname
                || ($match['custom_origin_server'] ?? null) !== $record->target_hostname) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-custom-hostname-no-longer-matches-the-f189cf7'));
            }
            $deleted = $this->api->request('DELETE', "/zones/$zone/custom_hostnames/$id", write: true);
            if (($deleted['id'] ?? null) !== $id) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.custom-hostname-deletion-was-not-confirmed-dd621c5'));
            }
        }
        $route = CloudflareRoute::where('site_environment_id', $record->site_environment_id)
            ->where('hostname', $domain->hostname)->where('kind', 'custom')->first();
        if ($route === null && $record->state !== 'cleanup_ingress') {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-prepared-hostname-ingress-reservation-is-missing-7797ce6'));
        }
        DB::transaction(function () use ($record, $fence): void {
            $environment = SiteEnvironment::lockForUpdate()->findOrFail($record->site_environment_id);
            $current = CloudflareHostname::lockForUpdate()->findOrFail($record->id);
            if ($environment->worker_action_pending !== $fence || $current->state !== $record->state
                || $current->request_key !== $record->request_key) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-custom-hostname-reservation-changed-during-deletion-0dadfb2'));
            }
            if ($current->state !== 'cleanup_ingress') {
                $current->update(['state' => 'cleanup_ingress']);
            }
        });
        if ($route !== null) {
            $this->routing->removeCustomHost($route);
        }
        DB::transaction(function () use ($record, $fence): void {
            $environment = SiteEnvironment::lockForUpdate()->findOrFail($record->site_environment_id);
            $current = CloudflareHostname::lockForUpdate()->findOrFail($record->id);
            if ($environment->worker_action_pending !== $fence || $current->state !== 'cleanup_ingress'
                || $current->request_key !== $record->request_key) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-hostname-manager.the-custom-hostname-reservation-changed-during-deletion-0dadfb2'));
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
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.cloudflare-hostname-manager.enter-the-domain-name-to-release-the-554a341')]);
            }
            $record = $domain->cloudflareHostname()->lockForUpdate()->firstOrFail();
            if ($record->site_environment_id !== null) {
                $environment = SiteEnvironment::lockForUpdate()->findOrFail($record->site_environment_id);
                abort_if(str_starts_with($environment->worker_action_pending ?? '', 'cleanup:')
                    || str_starts_with($environment->worker_action_pending ?? '', 'recovery:') || $environment->worker_deletion_pending, 409);
                if ($record->state === 'recorded' || $environment->url === 'https://'.$domain->hostname
                    || $environment->pending_url === 'https://'.$domain->hostname) {
                    throw ValidationException::withMessages(['domain' => Copy::text('messages.cloudflare-hostname-manager.delete-the-cloudflare-hostname-after-switching-the-9f4b4bf')]);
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
