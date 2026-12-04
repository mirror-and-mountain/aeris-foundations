<?php

namespace MM\Aeris\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\CloudflareHostname;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteAddressClaim;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Support\Copy;
use RuntimeException;

class SiteEnvironmentOperations
{
    /**
     * Resolve automatic addresses and unused verified domains for new environments.
     *
     * @param  Site  $site  The authorized logical site.
     * @return array{vanity: array<string, string|null>, custom: Collection<int, OrganizationDomain>} Available addresses.
     */
    public function creationAddresses(Site $site): array
    {
        $vanity = [];
        foreach (['development', 'staging', 'production'] as $name) {
            if (! $site->environments->contains('name', $name)) {
                $vanity[$name] = app(CloudflareRouting::class)->siteUrl($site->slug, $name, $site->rootEnvironment?->worker_connection_id);
            }
        }
        $domains = collect();
        if ($site->organization_id !== null && array_filter($vanity) !== []) {
            $domains = $site->organization->domains()->whereNotNull('verified_at')
                ->whereColumn('verified_hostname', 'hostname')
                ->whereNotIn('id', Site::whereNotNull('organization_domain_id')->select('organization_domain_id'))
                ->whereNotIn('hostname', SiteAddressClaim::select('hostname'))
                ->whereNotIn('hostname', CloudflareRoute::select('hostname'))
                ->whereDoesntHave('cloudflareHostname')
                ->orderBy('hostname')->get();
            $urls = $domains->map(fn ($domain) => 'https://'.$domain->hostname);
            $usedUrls = SiteEnvironment::whereIn('url', $urls)->orWhereIn('pending_url', $urls)
                ->get(['url', 'pending_url'])->flatMap(fn ($environment) => [$environment->url, $environment->pending_url]);
            $domains = $domains->reject(fn ($domain) => $usedUrls->contains('https://'.$domain->hostname))->values();
        }

        return ['vanity' => $vanity, 'custom' => $domains];
    }

    /**
     * Load shared collection data without contacting each environment's SSH service.
     *
     * @param  Site  $site  The authorized logical site.
     * @return array<string, mixed> The collection's cards, backups, policies and recent sync results.
     */
    public function recordData(Site $site): array
    {
        $site->load('environments.workerConnection', 'rootEnvironment');
        $workers = WorkerConnection::where('id', '!=', $site->rootEnvironment?->worker_connection_id);
        if ($site->organization_id !== null) {
            $workers->whereIn('id', $site->organization->workerAssignments()->select('worker_connection_id'));
        }
        $migrationWorkers = request()->routeIs('user.*') ? collect() : $workers->orderBy('name')->get(['id', 'name']);
        $migrationPlans = $migrationWorkers->mapWithKeys(function (WorkerConnection $worker) use ($site): array {
            try {
                return [$worker->id => app(SiteRecoveries::class)->migrationPlan($site, $worker->id) + ['error' => null]];
            } catch (RuntimeException $exception) {
                report($exception);

                return [$worker->id => ['error' => $exception->getMessage()]];
            }
        });

        return [
            'site' => $site,
            'templates' => $site->sync_templates ?? self::defaultTemplates(),
            'managedRoutes' => CloudflareRoute::where('kind', 'site')
                ->whereIn('site_environment_id', $site->environments->modelKeys())->get()->groupBy('site_environment_id'),
            'canChangeAddress' => $this->canChangeAddress($site),
            'managedAddresses' => $site->environments->mapWithKeys(fn ($environment) => [
                $environment->id => $this->managedAddressOptions($environment),
            ]),
            'readyAddresses' => $site->environments->mapWithKeys(fn ($environment) => [
                $environment->id => $this->managedAddressOptions($environment, true),
            ]),
            'availableCustomDomains' => $this->availableCustomDomains($site),
            'syncRuns' => SiteSyncRun::where('site_id', $site->id)->latest()->limit(10)->get(),
            'siteBackups' => SiteBackup::where('site_id', $site->id)->where('organization_id', $site->organization_id)
                ->with('organization', 'site')->latest()->orderByDesc('id')->get(),
            'siteRecoveries' => SiteRecovery::where('site_id', $site->id)->latest()->orderByDesc('id')->limit(10)->get(),
            'migrationWorkers' => $migrationWorkers,
            'migrationPlans' => $migrationPlans,
        ];
    }

    /**
     * Determine whether a site's organization can use managed address changes.
     *
     * @param  Site  $site  The authorized logical site.
     * @return bool Whether the organization's worker uses managed public routing.
     */
    public function canChangeAddress(Site $site): bool
    {
        return $site->rootEnvironment?->worker_connection_id !== null
            && app(CloudflareApi::class)->workerDomains($site->rootEnvironment->worker_connection_id)
            && $site->organization_id !== null;
    }

    /**
     * Offer verified domains that are not in use or reserved by an unfinished operation.
     *
     * @param  Site  $site  The authorized logical site.
     * @return Collection<int, OrganizationDomain> Domains available for address setup.
     */
    public function availableCustomDomains(Site $site): Collection
    {
        if (! $this->canChangeAddress($site)) {
            return collect();
        }
        $domains = $site->organization->domains()->with('cloudflareHostname.environment.site')
            ->whereNotNull('verified_at')->whereColumn('verified_hostname', 'hostname')
            ->whereNotIn('id', Site::whereNotNull('organization_domain_id')->select('organization_domain_id'))
            ->orderBy('hostname')->get();
        $urls = $domains->map(fn ($domain) => 'https://'.$domain->hostname);
        $used = SiteEnvironment::whereIn('url', $urls)->orWhereIn('pending_url', $urls)
            ->get(['url', 'pending_url'])->flatMap(fn ($environment) => [$environment->url, $environment->pending_url]);
        $claims = SiteAddressClaim::whereIn('hostname', $domains->pluck('hostname'))->get()->keyBy('hostname');
        $routes = CloudflareRoute::whereIn('hostname', $domains->pluck('hostname'))->get()->groupBy('hostname');

        return $domains->filter(function (OrganizationDomain $domain) use ($used, $claims, $routes, $site): bool {
            if ($used->contains('https://'.$domain->hostname)) {
                return false;
            }
            $resource = $domain->cloudflareHostname;
            if ($resource === null) {
                return ! $claims->has($domain->hostname) && ! $routes->has($domain->hostname);
            }
            if ($resource->state !== 'recorded' || $resource->remote_id === null) {
                return false;
            }
            $source = $resource->environment;
            if ($resource->site_environment_id !== null
                && ($source === null || $source->site->organization_id !== $site->organization_id
                    || $source->worker_action_pending || $source->worker_deletion_pending || ! $source->worker_claim_confirmed)) {
                return false;
            }

            return (! $claims->has($domain->hostname) || $claims[$domain->hostname]->site_environment_id === $resource->site_environment_id)
                && $routes->get($domain->hostname, collect())->every(fn ($route) => $route->kind === 'custom' && $route->site_environment_id === $resource->site_environment_id);
        })->values();
    }

    /**
     * Release a legacy site-wide domain association after its last confirmed address change.
     *
     * @param  SiteEnvironment  $environment  The updated environment inside its placement transaction.
     * @return void
     */
    public function releaseUnusedDomainAssociation(SiteEnvironment $environment): void
    {
        $site = $environment->site;
        if ($site->organization_domain_id === null) {
            return;
        }
        $domain = OrganizationDomain::findOrFail($site->organization_domain_id);
        Site::whereKey($site->id)->where('organization_domain_id', $domain->id)
            ->whereDoesntHave('environments', fn ($query) => $query->where(fn ($addresses) => $addresses
                ->where('url', 'https://'.$domain->hostname)->orWhere('url', 'like', 'https://%.'.$domain->hostname)
                ->orWhere('pending_url', 'https://'.$domain->hostname)->orWhere('pending_url', 'like', 'https://%.'.$domain->hostname)))
            ->update(['organization_domain_id' => null]);
    }

    /**
     * List configured vanity and prepared custom addresses belonging to an environment.
     *
     * @param  SiteEnvironment  $environment  The authorized environment.
     * @param  bool  $readyOnly  Exclude custom domains without successful DNS and TLS checks.
     * @return array<string, string> HTTPS origins mapped to their route type.
     */
    public function managedAddressOptions(SiteEnvironment $environment, bool $readyOnly = false): array
    {
        $routes = CloudflareRoute::where('site_environment_id', $environment->id)
            ->where('state', 'configured')
            ->whereHas('deployment', fn ($query) => $query->where('worker_connection_id', $environment->worker_connection_id))
            ->get();
        $vanity = $routes->where('kind', 'site');
        $options = [];
        foreach ($vanity as $route) {
            $options['https://'.$route->hostname] = 'vanity';
        }
        $resources = CloudflareHostname::with('domain')->where('site_environment_id', $environment->id)
            ->where('state', 'recorded')->whereNotNull('remote_id')->get();
        foreach ($resources as $resource) {
            $domain = $resource->domain;
            $target = $vanity->firstWhere('hostname', $resource->target_hostname);
            if ($domain !== null && $domain->organization_id === $environment->site->organization_id
                && $domain->verified_at !== null && $domain->verified_hostname === $domain->hostname
                && $target !== null && $target->deployment->zone_id === $resource->zone_id
                && (! $readyOnly || $resource->readyForUse())
                && $routes->where('kind', 'custom')->where('hostname', $domain->hostname)
                    ->where('cloudflare_deployment_id', $target->cloudflare_deployment_id)->isNotEmpty()) {
                $options['https://'.$domain->hostname] = 'custom';
            }
        }

        return $options;
    }

    /**
     * Refresh one instance's WordPress information without renaming its collection.
     *
     * @param  SiteEnvironment  $environment  The authorized instance snapshot.
     * @return void
     */
    public function updateInformation(SiteEnvironment $environment): void
    {
        $this->assertSyncIdle($environment->site);
        $this->assertIdle($environment);
        abort_unless($environment->status === 'ready', 409);
        $result = $this->workerFor($environment)->updateSiteInformation($environment->worker_site_slug);
        if ($result['port'] !== $environment->port || $result['status'] !== 'ready') {
            throw new RuntimeException(Copy::text('messages.site-environment-operations.the-worker-returned-an-unexpected-environment-port-300eee2'));
        }
        DB::transaction(function () use ($environment, $result): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $this->assertSnapshot($current, $environment);
            if (str_starts_with($result['url'], 'https://')) {
                $this->reserveAddress($current, $result['url']);
            }
            $current->update(['title' => $result['title'], 'url' => $result['url'],
                'error' => $result['error'], 'status_revision' => $current->status_revision + 1]);
            if ($environment->url !== $result['url'] && $environment->site->sync_templates !== null) {
                $environment->site->forceFill(['sync_applied_at' => null, 'sync_error' => Copy::text('messages.site-environment-operations.an-environment-address-changed-reapply-the-synchronization-d25663c')])->saveOrFail();
            }
        });
    }

    /**
     * Return safe explicit forward policies without selecting databases or content.
     *
     * @return array<string, array<string, bool>> The theme-only defaults.
     */
    public static function defaultTemplates(): array
    {
        return ['default' => [], 'development_to_staging' => ['theme' => true], 'staging_to_production' => ['theme' => true]];
    }

    /**
     * Reserve a hostname atomically before remote mutations, including uncertain requests.
     *
     * @param  SiteEnvironment  $environment  The durable environment reservation.
     * @param  string  $url  The validated HTTPS origin.
     * @return void
     */
    public function reserveAddress(SiteEnvironment $environment, string $url): void
    {
        $hostname = parse_url($url, PHP_URL_HOST);
        try {
            DB::transaction(function () use ($environment, $hostname): void {
                $claim = SiteAddressClaim::where('hostname', $hostname)->lockForUpdate()->first();
                if ($claim === null) {
                    SiteAddressClaim::create(['hostname' => $hostname, 'site_environment_id' => $environment->id]);
                } elseif ((int) $claim->site_environment_id !== $environment->id) {
                    throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-operations.this-hostname-is-reserved-by-another-environment-97a1285')]);
                }
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-operations.another-request-reserved-this-hostname-refresh-the-e709e7f')]);
        }
    }

    /**
     * Resolve the logical site's immutable worker after callers authorize the site.
     *
     * @param  SiteEnvironment  $environment  The authorized environment.
     * @return AerisWorker The authenticated worker connection.
     */
    public function workerFor(SiteEnvironment $environment): AerisWorker
    {
        $root = $environment->site->rootEnvironment()->firstOrFail();
        if (! $root->worker_claim_confirmed || ! $environment->worker_claim_confirmed
            || $root->worker_connection_id !== $environment->worker_connection_id
            || $environment->worker_site_slug === null) {
            throw new RuntimeException(Copy::text('messages.site-environment-operations.the-environment-does-not-have-a-confirmed-ed19a17'));
        }
        if ($root->worker_connection_id === null) {
            throw new RuntimeException(Copy::text('messages.site-environment-operations.this-environment-has-no-assigned-worker-no-04ea9f7'));
        }
        $connection = WorkerConnection::findOrFail($root->worker_connection_id);

        return AerisWorker::forConnection($connection);
    }

    /**
     * Refresh metadata without overwriting a concurrent lifecycle or address operation.
     *
     * @param  SiteEnvironment  $environment  The confirmed environment snapshot.
     * @return SiteEnvironment The refreshed record.
     */
    public function refresh(SiteEnvironment $environment): SiteEnvironment
    {
        $this->assertIdle($environment);
        $result = $this->workerFor($environment)->getSite($environment->worker_site_slug);
        if ($result['port'] !== $environment->port || $result['url'] !== $environment->url) {
            throw new RuntimeException(Copy::text('messages.site-environment-operations.the-worker-returned-an-unexpected-environment-url-50bed6a'));
        }

        return DB::transaction(function () use ($environment, $result): SiteEnvironment {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $this->assertSnapshot($current, $environment);
            $current->update([
                'status' => $result['status'], 'error' => $result['error'],
                'status_checked_at' => now(), 'status_check_error' => null,
                'status_revision' => $current->status_revision + 1,
            ]);

            return $current;
        });
    }

    /**
     * Install worker-owned sync credentials and configuration, never copying site data.
     *
     * @param  Site  $site  The authorized logical site.
     * @return array{configured: bool, environments: array<int, string>, pending: array<int, string>} The worker result.
     */
    public function apply(Site $site): array
    {
        $site = $site->fresh();
        $templates = $site->sync_templates;
        $root = $site->rootEnvironment()->firstOrFail();
        foreach ($site->environments as $environment) {
            $this->assertIdle($environment);
        }
        try {
            $result = $this->workerFor($root)->configureEnvironments($root->worker_site_slug, $templates ?? self::defaultTemplates());
            $complete = $result['configured'] && $result['pending'] === [];
            DB::transaction(function () use ($site, $templates, $complete): void {
                $current = Site::lockForUpdate()->findOrFail($site->id);
                if ($current->sync_templates !== $templates) {
                    throw new RuntimeException(Copy::text('messages.site-environment-operations.the-synchronization-policy-changed-while-it-was-3ab708e'));
                }
                $current->forceFill(['sync_applied_at' => $complete ? now() : null, 'sync_error' => null])->saveOrFail();
            });
        } catch (RuntimeException $exception) {
            $site->forceFill(['sync_error' => $exception->getMessage(), 'sync_applied_at' => null])->saveOrFail();
            throw $exception;
        }

        return $result;
    }

    /**
     * Require an idle confirmed reservation before worker operations.
     *
     * @param  SiteEnvironment  $environment  The environment snapshot.
     * @return void
     */
    public function assertIdle(SiteEnvironment $environment): void
    {
        abort_unless($environment->worker_claim_confirmed && ! $environment->worker_deletion_pending
            && $environment->worker_action_pending === null, 409);
    }

    /**
     * Keep queued and unresolved data operations isolated from instance mutations.
     *
     * @param  Site  $site  The logical collection.
     * @return void
     */
    public function assertSyncIdle(Site $site): void
    {
        abort_if(SiteRecovery::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists(),
            409, Copy::text('messages.guards.wait-for-the-site-restore-or-move-5b6741b'));
        abort_if(SiteSyncRun::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown'])->exists(),
            409, Copy::text('messages.guards.resolve-the-current-synchronization-before-changing-environments-903239a'));
        abort_if($site->environments()->where('worker_action_pending', 'like', 'sync:%')->exists(),
            409, Copy::text('messages.guards.ask-a-portal-administrator-to-inspect-and-b456f7b'));
    }

    /**
     * Check the live workspace before reserving a queued data operation.
     *
     * @param  Site  $site  Authorized logical collection.
     * @return void
     */
    public function assertThemeEditingClosed(Site $site): void
    {
        $development = $site->environments()->where('name', 'development')->where('worker_claim_confirmed', true)->first();
        if ($development) {
            $this->workerFor($development)->assertThemeEditingClosed($development->worker_site_slug);
        }
    }

    /**
     * Verify the saved identity and revision before accepting a remote result.
     *
     * @param  SiteEnvironment  $current  The locked record.
     * @param  SiteEnvironment  $snapshot  The pre-request record.
     * @return void
     */
    public function assertSnapshot(SiteEnvironment $current, SiteEnvironment $snapshot): void
    {
        $this->assertIdle($current);
        abort_unless($current->status_revision === $snapshot->status_revision
            && $current->worker_connection_id === $snapshot->worker_connection_id
            && $current->worker_site_slug === $snapshot->worker_site_slug
            && $current->url === $snapshot->url && $current->port === $snapshot->port, 409);
    }
}
