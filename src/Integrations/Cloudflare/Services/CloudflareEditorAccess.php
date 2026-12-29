<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\EnvironmentHostnames;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Services\AerisWorker;

class CloudflareEditorAccess
{
    /**
     * Reuse portal-owned DNS and tunnel operations for development access.
     *
     * @param  CloudflareApi  $api  Connected provider settings and API.
     * @param  CloudflareRouting  $routing  Owned tunnel routing.
     * @param  EnvironmentHostnames  $hostnames  DNS name validation.
     * @return void
     */
    public function __construct(private CloudflareApi $api, private CloudflareRouting $routing, private EnvironmentHostnames $hostnames) {}

    /**
     * Check the explicit integration and worker assignment without provider writes.
     *
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @return bool Whether Cloudflare environment access is enabled.
     */
    public function enabled(SiteEnvironment $environment): bool
    {
        return $environment->worker_connection_id !== null
            && $this->api->workerDomains($environment->worker_connection_id);
    }

    /**
     * Publish each new development site's SSH alias when its worker is configured.
     *
     * @param  SiteEnvironment  $environment  Confirmed development environment.
     * @param  AerisWorker  $worker  Verified assigned worker.
     * @return void
     */
    public function provisionSSH(SiteEnvironment $environment, AerisWorker $worker): void
    {
        // Recoveries publish routes from unsaved placements, so only the persisted row proves the environment is settled.
        $persisted = SiteEnvironment::find($environment->id);
        if ($environment->name !== 'development' || $persisted === null) {
            return;
        }
        foreach ([$environment, $persisted] as $state) {
            if ($state->worker_action_pending !== null || $state->worker_deletion_pending || ! $state->worker_claim_confirmed
                || $state->worker_connection_id !== $environment->worker_connection_id) {
                return;
            }
        }
        if ($environment->worker_site_slug !== $persisted->worker_site_slug) {
            return;
        }
        if (! $worker->identity()['development_ssh_supported']) {
            return;
        }
        $status = $worker->developmentSSH($environment->worker_site_slug, $environment->site->hostedApplication());
        if ($status['available'] && $status['hostname'] !== '') {
            $this->ssh($environment, $status['hostname']);
        }
    }

    /**
     * Require the environment's settled, portal-owned site route.
     *
     * @param  SiteEnvironment  $environment  Authorized development environment.
     * @return CloudflareRoute Verified site route and tunnel placement.
     */
    private function siteRoute(SiteEnvironment $environment): CloudflareRoute
    {
        if (! $this->enabled($environment)) {
            throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.cloudflare-required'));
        }
        $route = CloudflareRoute::with('deployment')->where('site_environment_id', $environment->id)
            ->where('kind', 'site')->where('state', 'configured')
            ->whereHas('deployment', fn ($query) => $query->where('worker_connection_id', $environment->worker_connection_id)
                ->whereIn('state', ['configured', 'running'])->whereNotNull('tunnel_id'))->first();
        if ($route === null || $route->deployment->zone_id !== $this->api->setting('zone_id')
            || $route->deployment->account_id !== $this->api->setting('account_id')) {
            throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.routing-required'));
        }

        return $route;
    }

    /**
     * Configure a separate browser origin through the existing worker tunnel.
     *
     * @param  SiteEnvironment  $environment  Authorized development environment.
     * @param  AerisWorker  $worker  Verified environment worker.
     * @return string Expected browser editor HTTPS origin.
     */
    public function browser(SiteEnvironment $environment, AerisWorker $worker): string
    {
        if ($environment->name !== 'development') {
            throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.cloudflare-required'));
        }
        $site = $this->siteRoute($environment);
        $this->routing->ensureWorkerTunnel($environment->worker_connection_id);
        $hostname = 'editor-'.$site->hostname;
        if (! $this->hostnames->validBaseDomain($hostname)) {
            throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.invalid-hostname'));
        }
        $origin = 'https://'.$hostname;
        $gateway = $worker->themeEditorOrigin($environment->worker_site_slug, $origin);
        $target = 'http://localhost:'.$gateway['port'];
        $route = CloudflareRoute::where('hostname', $hostname)->first();
        if ($route !== null && ($route->cloudflare_deployment_id !== $site->cloudflare_deployment_id
            || $route->site_environment_id !== $environment->id || $route->kind !== 'editor' || $route->origin !== $target)) {
            throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.route-conflict'));
        }
        if ($route === null) {
            $route = $this->routing->reserve($site->deployment, $hostname, $target, 'editor', $environment->id, zoneId: $site->zone_id);
        }
        $this->routing->reconcile($route);

        return $origin;
    }

    /**
     * Remove the owned browser route after the worker confirms session shutdown.
     *
     * @param  SiteEnvironment  $environment  Authorized development environment.
     * @return void
     */
    public function closeBrowser(SiteEnvironment $environment): void
    {
        foreach (CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'editor')->get() as $route) {
            $this->routing->remove($route, $route->hostname);
        }
    }

    /**
     * Provision DNS-only native SSH without proxying it through Cloudflare.
     *
     * @param  SiteEnvironment  $environment  Authorized development environment.
     * @param  string  $target  Worker-configured reachable SSH hostname or address.
     * @return string Per-environment SSH hostname.
     */
    public function ssh(SiteEnvironment $environment, string $target): string
    {
        $site = $this->siteRoute($environment);
        $existing = CloudflareSSHHostname::where('site_environment_id', $environment->id)->first();
        $hostname = $existing?->hostname ?? $this->availableSSHHostname($environment, $site);
        $type = filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 'A'
            : (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 'AAAA' : 'CNAME');
        if (! $this->hostnames->validBaseDomain($hostname)
            || ($type === 'CNAME' && (! $this->hostnames->validBaseDomain($target) || $hostname === $target))) {
            throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.invalid-hostname'));
        }
        $this->api->token(true);
        $record = DB::transaction(function () use ($environment, $site, $hostname, $target, $type): CloudflareSSHHostname {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            if ($current->worker_connection_id !== $environment->worker_connection_id || $current->worker_action_pending !== null
                || $current->worker_deletion_pending || $current->worker_site_slug !== $environment->worker_site_slug) {
                throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.route-conflict'));
            }
            $record = CloudflareSSHHostname::where('site_environment_id', $current->id)->lockForUpdate()->first();
            if ($record !== null && ($record->zone_id !== $site->dnsZoneId() || $record->hostname !== $hostname
                || $record->state === 'deleting'
                || ($record->pending_target !== null && ($record->pending_target !== $target || $record->pending_record_type !== $type)))) {
                throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.route-conflict'));
            }
            if ($record !== null && ($record->target !== $target || $record->record_type !== $type)) {
                $record->update(['pending_target' => $target, 'pending_record_type' => $type, 'state' => 'updating']);
            }

            return $record ?? CloudflareSSHHostname::create(['site_environment_id' => $current->id,
                'zone_id' => $site->dnsZoneId(), 'hostname' => $hostname, 'record_type' => $type,
                'target' => $target, 'state' => 'pending']);
        });
        try {
            $this->reconcileSSH($record);
        } catch (CloudflareOperationException $exception) {
            CloudflareSSHHostname::whereKey($record->id)->where('state', '!=', 'deleting')
                ->update(['state' => 'error', 'error' => $exception->getMessage()]);
            throw $exception;
        }

        return $hostname;
    }

    /**
     * Choose a stable SSH alias without adopting or changing occupied names.
     *
     * @param  SiteEnvironment  $environment  Authorized development environment.
     * @param  CloudflareRoute  $site  Settled managed site route.
     * @return string Available DNS-only hostname.
     */
    private function availableSSHHostname(SiteEnvironment $environment, CloudflareRoute $site): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $label = $attempt === 0 ? 'ssh' : 'ssh-'.$environment->id.($attempt === 1 ? '' : '-'.$attempt);
            $hostname = $label.'.'.$site->hostname;
            if (! $this->hostnames->validBaseDomain($hostname)) {
                throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.invalid-hostname'));
            }
            if (CloudflareSSHHostname::where('hostname', $hostname)->exists() || CloudflareRoute::where('hostname', $hostname)->exists()) {
                continue;
            }
            $records = $this->api->request('GET', '/zones/'.$site->dnsZoneId().'/dns_records', ['name' => $hostname]);
            if (! array_is_list($records)) {
                throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
            }
            if ($records === []) {
                return $hostname;
            }
        }

        throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.ssh-hostnames-in-use'));
    }

    /**
     * Confirm exact ownership before creating or reusing an unproxied DNS record.
     *
     * @param  CloudflareSSHHostname  $record  Persisted hostname reservation.
     * @return void
     */
    private function reconcileSSH(CloudflareSSHHostname $record): void
    {
        DB::transaction(function () use ($record): void {
            $record = CloudflareSSHHostname::lockForUpdate()->findOrFail($record->id);
            $records = $this->api->request('GET', "/zones/{$record->zone_id}/dns_records", ['name' => $record->hostname]);
            if (! array_is_list($records) || count($records) > 1) {
                throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
            }
            $owned = null;
            foreach ($records as $remote) {
                if (! is_array($remote) || (! $this->matchesSSH($record, $remote)
                    && ! ($record->pending_target !== null && $this->matchesSSH($record, $remote, true))) || $owned !== null) {
                    throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
                }
                $owned = $remote;
            }
            if ($record->pending_target !== null) {
                if ($owned === null) {
                    throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
                }
                if (! $this->matchesSSH($record, $owned, true)) {
                    $id = $this->api->identifier($owned['id'] ?? null, '/\A[a-f0-9]{32}\z/i');
                    $owned = $this->api->request('PUT', "/zones/{$record->zone_id}/dns_records/$id", [
                        'type' => $record->pending_record_type, 'name' => $record->hostname, 'content' => $record->pending_target,
                        'proxied' => false, 'ttl' => 300, 'comment' => $this->marker($record),
                    ], true);
                }
                if (! $this->matchesSSH($record, $owned, true)) {
                    throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
                }
                $record->target = $record->pending_target;
                $record->record_type = $record->pending_record_type;
            }
            if ($owned === null) {
                if ($record->dns_id !== null) {
                    throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
                }
                $owned = $this->api->request('POST', "/zones/{$record->zone_id}/dns_records", [
                    'type' => $record->record_type, 'name' => $record->hostname, 'content' => $record->target,
                    'proxied' => false, 'ttl' => 300, 'comment' => $this->marker($record),
                ], true);
            }
            if (! $this->matchesSSH($record, $owned)) {
                throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
            }
            $id = $this->api->identifier($owned['id'] ?? null, '/\A[a-f0-9]{32}\z/i');
            $record->update(['dns_id' => $id, 'state' => 'configured', 'error' => null,
                'pending_target' => null, 'pending_record_type' => null]);
        });
    }

    /**
     * Compare a DNS response with the exact portal-owned native SSH reservation.
     *
     * @param  CloudflareSSHHostname  $record  Persisted hostname reservation.
     * @param  array<string, mixed>  $remote  Provider DNS record.
     * @param  bool  $pending  Match the reserved destination during a worker address change.
     * @return bool Whether identity, routing and ownership match.
     */
    private function matchesSSH(CloudflareSSHHostname $record, array $remote, bool $pending = false): bool
    {
        return ($remote['name'] ?? null) === $record->hostname && ($remote['type'] ?? null) === ($pending ? $record->pending_record_type : $record->record_type)
            && ($remote['content'] ?? null) === ($pending ? $record->pending_target : $record->target) && ($remote['proxied'] ?? null) === false
            && ($remote['comment'] ?? null) === $this->marker($record)
            && ($record->dns_id === null || ($remote['id'] ?? null) === $record->dns_id);
    }

    /**
     * Build the provider ownership marker without exposing credentials.
     *
     * @param  CloudflareSSHHostname  $record  Persisted hostname reservation.
     * @return string Portal-specific DNS ownership marker.
     */
    private function marker(CloudflareSSHHostname $record): string
    {
        return 'aeris:'.$this->api->setting('instance_id').':ssh:'.$record->id;
    }

    /**
     * Delete native SSH DNS only while an environment deletion is fenced.
     *
     * @param  int  $environmentId  Authorized environment being removed.
     * @param  string  $fence  Exclusive environment deletion reservation.
     * @return void
     */
    public function removeSSH(int $environmentId, string $fence): void
    {
        DB::transaction(function () use ($environmentId, $fence): void {
            $environment = SiteEnvironment::lockForUpdate()->findOrFail($environmentId);
            if ($environment->worker_action_pending !== $fence) {
                throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.route-conflict'));
            }
            $record = CloudflareSSHHostname::where('site_environment_id', $environmentId)->lockForUpdate()->first();
            if ($record === null) {
                return;
            }
            $record->update(['state' => 'deleting']);
            $records = $this->api->request('GET', "/zones/{$record->zone_id}/dns_records", ['name' => $record->hostname]);
            if (! array_is_list($records) || count($records) > 1) {
                throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
            }
            foreach ($records as $remote) {
                if (! is_array($remote) || (! $this->matchesSSH($record, $remote)
                    && ! ($record->pending_target !== null && $this->matchesSSH($record, $remote, true)))) {
                    throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
                }
                $id = $this->api->identifier($remote['id'] ?? null, '/\A[a-f0-9]{32}\z/i');
                $deleted = $this->api->request('DELETE', "/zones/{$record->zone_id}/dns_records/$id", write: true);
                if (($deleted['id'] ?? null) !== $id) {
                    throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
                }
            }
            if ($this->api->request('GET', "/zones/{$record->zone_id}/dns_records", ['name' => $record->hostname]) !== []) {
                throw new CloudflareOperationException(Copy::text('pages.sites.environments.theme-editor.dns-conflict'));
            }
            $record->deleteOrFail();
        });
    }
}
