<?php

namespace MM\Aeris\Api\Support;

use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Models\OrganizationDomain;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\EnvironmentUptime;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;

class ApiResources
{
    /**
     * Serialize synchronization progress without internal worker operation metadata.
     *
     * @param  SiteSyncRun  $run  Authorized synchronization.
     * @return array<string, mixed>
     */
    public static function sync(SiteSyncRun $run): array
    {
        return $run->only(['id', 'site_id', 'source', 'destination', 'state', 'phase',
            'selection', 'safety_backup_id', 'error', 'created_at', 'updated_at', 'finished_at']);
    }

    /**
     * Serialize recovery progress without transfer or routing metadata.
     *
     * @param  SiteRecovery  $recovery  Authorized recovery.
     * @return array<string, mixed>
     */
    public static function recovery(SiteRecovery $recovery): array
    {
        return $recovery->only(['id', 'site_id', 'kind', 'state', 'phase',
            'destination_worker_id', 'error', 'created_at', 'updated_at', 'finished_at']);
    }

    /**
     * Expose actionable DNS instructions only through the dedicated domain permission.
     *
     * @param  OrganizationDomain  $domain  The authorized domain claim.
     * @return array<string, mixed>
     */
    public static function domain(OrganizationDomain $domain): array
    {
        $resource = $domain->cloudflareHostname;
        $resource?->setRelation('domain', $domain);
        $verified = $domain->verified_at !== null && $domain->verified_hostname === $domain->hostname;
        $ready = $verified && ($resource?->readyForUse() ?? false);
        $validation = $resource?->validation ?? [];
        $records = [[
            'purpose' => 'ownership', 'type' => 'TXT', 'name' => '_aeris-verification.'.$domain->hostname,
            'value' => 'aeris-domain-verification='.$domain->verification_token,
        ]];
        if ($resource?->target_hostname) {
            $records[] = ['purpose' => 'routing', 'type' => 'CNAME', 'name' => $domain->hostname, 'value' => $resource->target_hostname];
        }
        foreach ($validation['validation'] ?? [] as $record) {
            $records[] = ['purpose' => 'certificate_validation', 'type' => $record['type'], 'name' => $record['name'], 'value' => $record['value']];
        }

        return $domain->only(['id', 'organization_id', 'hostname', 'verified_at', 'created_at', 'updated_at']) + [
            'ownership_verified' => $verified,
            'ready_for_use' => $ready,
            'readiness' => [
                'routing_state' => $resource?->state,
                'site_environment_id' => $resource?->site_environment_id,
                'provider_status' => $validation['status'] ?? null,
                'certificate_status' => $validation['certificate'] ?? null,
                'dns_matches' => $validation['dns_matches'] ?? null,
                'checked_at' => $resource?->validated_at,
            ],
            'records' => collect($records)->unique(fn (array $record) => json_encode($record))->values()->all(),
            'message' => match (true) {
                ! $verified => 'Publish the ownership TXT record, then verify this domain.',
                $resource === null => 'Ownership verified. Prepare routing for the selected environment to obtain its DNS records.',
                $ready => 'Domain ownership, DNS routing and TLS are ready. You can now set the environment address.',
                $resource->state !== 'recorded' => 'Routing setup is not confirmed. Resolve the existing reservation before preparing this domain again.',
                default => 'The domain is not ready yet. Publish the routing and certificate records, then check readiness again.',
            },
        ];
    }

    /**
     * Serialize user data without authentication secrets or MFA state.
     *
     * @param  User  $user  The authorized account.
     * @return array<string, mixed>
     */
    public static function user(User $user): array
    {
        return $user->only(['id', 'name', 'email', 'role', 'email_verified_at', 'created_at', 'updated_at'])
            + ['organization_ids' => $user->organizationAssignments()->orderBy('organization_id')->pluck('organization_id')->all()];
    }

    /**
     * Serialize worker observations without worker credentials or private identities.
     *
     * @param  WorkerConnection  $worker  The authorized registered worker.
     * @return array<string, mixed>
     */
    public static function worker(WorkerConnection $worker): array
    {
        return $worker->only(['id', 'name', 'url', 'server_label', 'tags', 'installed_version',
            'connection_status', 'checked_at', 'last_seen_at', 'resource_status']);
    }

    /**
     * Serialize organization metadata and its current worker assignments.
     *
     * @param  Organization  $organization  The authorized organization.
     * @return array<string, mixed>
     */
    public static function organization(Organization $organization): array
    {
        return $organization->only(['id', 'name', 'slug', 'domain_limit', 'site_limit', 'created_at', 'updated_at'])
            + ['worker_ids' => $organization->workerAssignments()->orderBy('worker_connection_id')->pluck('worker_connection_id')->all()];
    }

    /**
     * Serialize a logical site and its environments using explicit public fields.
     *
     * @param  Site  $site  The authorized logical site.
     * @return array<string, mixed>
     */
    public static function site(Site $site): array
    {
        return $site->only(['id', 'organization_id', 'slug', 'title', 'resource_plan', 'reserve_all_environments', 'created_at', 'updated_at'])
            + ['environments' => $site->environments->map(fn (SiteEnvironment $environment) => static::environment($environment))->all()];
    }

    /**
     * Serialize environment state without administrative passwords or SSH keys.
     *
     * @param  SiteEnvironment  $environment  The authorized environment.
     * @return array<string, mixed>
     */
    public static function environment(SiteEnvironment $environment): array
    {
        $url = $environment->browserUrl();

        return $environment->only(['id', 'site_id', 'name', 'worker_connection_id', 'worker_site_slug',
            'status', 'url', 'port', 'pending_url', 'worker_claim_confirmed', 'worker_action_pending',
            'worker_deletion_pending', 'resource_allocation', 'status_revision', 'status_checked_at',
            'status_check_error', 'uptime_enabled', 'uptime_error', 'error', 'created_at', 'updated_at']) + [
                'uptime_state' => EnvironmentUptime::displayState($environment),
                'display_status' => $environment->displayStatus(),
                'runtime_ready' => $environment->displayStatus() === 'ready' && $environment->worker_claim_confirmed
                    && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending,
                'links' => ['site' => $url, 'wordpress_admin' => $url === null ? null : rtrim($url, '/').'/wp-admin/'],
            ];
    }
}
