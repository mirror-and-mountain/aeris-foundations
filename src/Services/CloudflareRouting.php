<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\WorkerConnection;
use RuntimeException;

class CloudflareRouting
{
    /**
     * Create the service with its dependencies.
     *
     * @param  CloudflareApi  $api
     * @param  AerisWorker  $defaultWorker
     * @return void
     */
    public function __construct(private CloudflareApi $api, private AerisWorker $defaultWorker) {}

    /**
     * Reserve and create a separate portal-owned tunnel without importing existing tunnels.
     *
     * @param  int|null  $workerId  The saved worker, or the default worker.
     * @return CloudflareDeployment The durable resource reservation.
     */
    public function create(?int $workerId): CloudflareDeployment
    {
        $account = $this->api->identifier($this->api->setting('account_id'), '/\A[a-f0-9]{32}\z/i');
        $zone = $this->api->identifier($this->api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i');
        $this->api->token(true);
        $key = $workerId === null ? 'default' : 'worker:'.$workerId;
        $record = DB::connection()->transaction(function () use ($key, $workerId, $account, $zone): CloudflareDeployment {
            if ($workerId !== null) {
                WorkerConnection::lockForUpdate()->findOrFail($workerId);
            }
            if (CloudflareDeployment::where('worker_key', $key)->lockForUpdate()->exists()) {
                throw new CloudflareOperationException('This worker already has a managed tunnel or an unresolved reservation.');
            }

            return CloudflareDeployment::create([
                'worker_key' => $key, 'worker_connection_id' => $workerId,
                'account_id' => $account, 'zone_id' => $zone,
                'name' => 'aeris-'.Str::uuid(), 'state' => 'creating',
            ]);
        });
        try {
            $result = $this->api->request('POST', "/accounts/$account/cfd_tunnel", ['name' => $record->name, 'config_src' => 'cloudflare'], true);
            $id = $this->api->identifier($result['id'] ?? null, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
            if (($result['name'] ?? null) !== $record->name) {
                throw new CloudflareOperationException('Cloudflare returned a different tunnel. Inspect the retained reservation.');
            }
            $record->update(['tunnel_id' => $id, 'state' => 'configured', 'error' => null]);
        } catch (CloudflareOperationException $exception) {
            $record->update(['state' => 'uncertain', 'error' => $exception->getMessage()]);
            throw $exception;
        }

        return $record;
    }

    /**
     * Start only the worker's portal-managed connector using its private token file.
     *
     * @param  CloudflareDeployment  $deployment  The owned tunnel.
     * @return void
     */
    public function start(CloudflareDeployment $deployment): void
    {
        if ($deployment->tunnel_id === null || $deployment->state === 'deleting') {
            throw new CloudflareOperationException('Resolve the tunnel reservation before deploying a connector.');
        }
        $token = $this->api->tunnelToken($deployment->account_id, $deployment->tunnel_id);
        try {
            $this->worker($deployment)->configureConnector($deployment->tunnel_id, $token);
        } catch (RuntimeException $exception) {
            $deployment->update(['error' => 'The connector could not be confirmed. Inspect the worker before retrying.']);
            throw $exception;
        }
        $deployment->update(['state' => 'running', 'error' => null]);
    }

    /**
     * Stop this managed connector without touching manually launched cloudflared processes.
     *
     * @param  CloudflareDeployment  $deployment  The owned tunnel.
     * @return void
     */
    public function stop(CloudflareDeployment $deployment): void
    {
        $this->worker($deployment)->stopConnector($deployment->tunnel_id);
        $deployment->update(['state' => 'configured']);
    }

    /**
     * Generate an optional default hostname before WordPress is provisioned.
     *
     * @param  string  $slug  The stable theme slug.
     * @param  string  $environment  The environment name.
     * @param  int|null  $workerId  The site's fixed worker.
     * @return string|null The HTTPS origin, when automatic routing is enabled.
     */
    public function siteUrl(string $slug, string $environment, ?int $workerId): ?string
    {
        if (! $this->api->automaticDomains()) {
            return null;
        }
        $this->deployment($workerId);
        try {
            $host = app(EnvironmentHostnames::class)->forSite($slug, $environment, (string) $this->api->setting('base_domain'));
        } catch (InvalidArgumentException $exception) {
            throw new CloudflareOperationException('Automatic domains require a DNS-compatible theme slug and base domain without underscores or oversized labels.', previous: $exception);
        }

        return 'https://'.$host;
    }

    /**
     * Publish a confirmed site's generated vanity hostname through its fixed worker.
     *
     * @param  SiteEnvironment  $environment  The confirmed environment.
     * @return void
     */
    public function publishSite(SiteEnvironment $environment): void
    {
        if (! $this->api->automaticDomains()) {
            return;
        }
        $expected = $this->siteUrl($environment->site->slug, $environment->name, $environment->worker_connection_id);
        if ($environment->url !== $expected || ! $environment->worker_claim_confirmed) {
            throw new CloudflareOperationException('The confirmed worker URL does not match the reserved automatic hostname.');
        }
        $deployment = $this->deployment($environment->worker_connection_id);
        $route = $this->reserve($deployment, parse_url($expected, PHP_URL_HOST), 'http://localhost:'.$environment->port, 'site', $environment->id);
        $this->reconcile($route);
    }

    /**
     * Reserve a hostname without adopting any pre-existing DNS record.
     *
     * @param  CloudflareDeployment  $deployment  The owned tunnel.
     * @param  string  $hostname  The exact public DNS name.
     * @param  string  $origin  The worker-local origin.
     * @param  string  $kind  The portal, site or SSH route type.
     * @param  int|null  $environmentId  The related environment.
     * @param  array<string, string>  $originRequest  Verified TLS options.
     * @return CloudflareRoute The pending route.
     */
    public function reserve(CloudflareDeployment $deployment, string $hostname, string $origin, string $kind, ?int $environmentId = null, array $originRequest = []): CloudflareRoute
    {
        if (! app(EnvironmentHostnames::class)->validBaseDomain($hostname) || $deployment->tunnel_id === null) {
            throw new CloudflareOperationException('A valid hostname and configured tunnel are required.');
        }
        $zone = $this->api->request('GET', "/zones/{$deployment->zone_id}");
        if (($zone['id'] ?? null) !== $deployment->zone_id || ($zone['account']['id'] ?? null) !== $deployment->account_id
            || ! is_string($zone['name'] ?? null)
            || ($hostname !== $zone['name'] && ! str_ends_with($hostname, '.'.$zone['name']))) {
            throw new CloudflareOperationException('The hostname must belong to the configured Cloudflare zone and account.');
        }

        return DB::connection()->transaction(function () use ($deployment, $hostname, $origin, $kind, $environmentId, $originRequest): CloudflareRoute {
            $existing = CloudflareRoute::where('hostname', $hostname)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->cloudflare_deployment_id !== $deployment->id || $existing->site_environment_id !== $environmentId
                    || $existing->kind !== $kind || $existing->origin !== $origin) {
                    throw new CloudflareOperationException('This hostname is already reserved for a different route.');
                }

                return $existing;
            }

            return $deployment->routes()->create([
                'site_environment_id' => $environmentId, 'kind' => $kind, 'hostname' => $hostname,
                'origin' => $origin, 'origin_request' => $originRequest, 'state' => 'pending',
            ]);
        });
    }

    /**
     * Reconcile owned ingress and DNS while preserving unrelated provider resources.
     *
     * @param  CloudflareRoute  $route  The reserved route.
     * @return void
     */
    public function reconcile(CloudflareRoute $route): void
    {
        if ($route->state === 'deleting') {
            throw new CloudflareOperationException('Finish deleting this route rather than recreating its DNS.');
        }
        try {
            $deployment = $route->deployment;
            $records = $this->api->request('GET', "/zones/{$deployment->zone_id}/dns_records", ['name' => $route->hostname]);
            $marker = 'aeris:'.$this->api->setting('instance_id').':route:'.$route->id;
            $owned = null;
            foreach ($records as $record) {
                if (! is_array($record) || ($record['name'] ?? null) !== $route->hostname
                    || ($record['comment'] ?? null) !== $marker || ($record['type'] ?? null) !== 'CNAME'
                    || ($record['content'] ?? null) !== $deployment->tunnel_id.'.cfargotunnel.com') {
                    throw new CloudflareOperationException('Existing DNS records are not owned by this route. They were not changed.');
                }
                if ($owned !== null) {
                    throw new CloudflareOperationException('Multiple DNS records require operator inspection.');
                }
                $owned = $record;
            }
            $this->ingress($deployment);
            if ($owned === null) {
                $owned = $this->api->request('POST', "/zones/{$deployment->zone_id}/dns_records", [
                    'type' => 'CNAME', 'name' => $route->hostname,
                    'content' => $deployment->tunnel_id.'.cfargotunnel.com', 'proxied' => true, 'ttl' => 1,
                    'comment' => $marker,
                ], true);
            }
            $id = $this->api->identifier($owned['id'] ?? null, '/\A[a-f0-9]{32}\z/i');
            if (($owned['name'] ?? null) !== $route->hostname || ($owned['content'] ?? null) !== $deployment->tunnel_id.'.cfargotunnel.com'
                || ($owned['type'] ?? null) !== 'CNAME' || ($owned['proxied'] ?? null) !== true || ($owned['comment'] ?? null) !== $marker) {
                throw new CloudflareOperationException('Cloudflare returned an unexpected DNS record. Inspect the retained route.');
            }
            $route->update(['dns_id' => $id, 'state' => 'configured', 'error' => null]);
        } catch (CloudflareOperationException $exception) {
            $route->update(['state' => 'error', 'error' => $exception->getMessage()]);
            throw $exception;
        }
    }

    /**
     * Remove only the DNS record reserved by this route, then remove its ingress.
     *
     * @param  CloudflareRoute  $route  The owned route.
     * @param  string  $confirmation  The exact hostname confirmation.
     * @return void
     */
    public function remove(CloudflareRoute $route, string $confirmation): void
    {
        if ($confirmation !== $route->hostname) {
            throw new CloudflareOperationException('Confirm the exact hostname before deleting this route.');
        }
        $deployment = $route->deployment;
        $records = $this->api->request('GET', "/zones/{$deployment->zone_id}/dns_records", ['name' => $route->hostname]);
        $marker = 'aeris:'.$this->api->setting('instance_id').':route:'.$route->id;
        if (count($records) > 1) {
            throw new CloudflareOperationException('Multiple DNS records require inspection before removing this route.');
        }
        if ($records !== []) {
            $remote = $records[0];
            if (($remote['name'] ?? null) !== $route->hostname || ($remote['comment'] ?? null) !== $marker
                || ($remote['type'] ?? null) !== 'CNAME'
                || ($remote['content'] ?? null) !== $deployment->tunnel_id.'.cfargotunnel.com'
                || ($route->dns_id !== null && ($remote['id'] ?? null) !== $route->dns_id)) {
                throw new CloudflareOperationException('The DNS record no longer matches this portal ownership marker and tunnel.');
            }
            $id = $this->api->identifier($remote['id'] ?? null, '/\A[a-f0-9]{32}\z/i');
            $route->update(['state' => 'deleting', 'dns_id' => $id]);
            $deleted = $this->api->request('DELETE', "/zones/{$deployment->zone_id}/dns_records/$id", write: true);
            if (($deleted['id'] ?? null) !== $id) {
                throw new CloudflareOperationException('DNS deletion was not confirmed. Inspect the retained route.');
            }
        } else {
            $route->update(['state' => 'deleting']);
        }
        $this->ingress($deployment);
        if ($route->site_environment_id !== null && $route->kind === 'site') {
            $environment = SiteEnvironment::findOrFail($route->site_environment_id);
            $this->worker($deployment)->releaseManagedIngress($environment->worker_site_slug, $route->hostname);
        }
        $route->deleteOrFail();
    }

    /**
     * Serialize tunnel configuration updates and retain unrelated ingress entries.
     *
     * @param  CloudflareDeployment  $deployment  The managed tunnel.
     * @return void
     */
    private function ingress(CloudflareDeployment $deployment): void
    {
        DB::connection()->transaction(function () use ($deployment): void {
            $current = CloudflareDeployment::lockForUpdate()->findOrFail($deployment->id);
            $path = "/accounts/{$current->account_id}/cfd_tunnel/{$current->tunnel_id}/configurations";
            $remote = $this->api->request('GET', $path);
            if (! is_array($remote['config'] ?? null)) {
                throw new CloudflareOperationException('Cloudflare returned an invalid tunnel configuration.');
            }
            $entries = $remote['config']['ingress'] ?? [];
            if (! is_array($entries)) {
                throw new CloudflareOperationException('Cloudflare returned invalid ingress entries.');
            }
            $owned = $current->routes()->get();
            $hostnames = $owned->pluck('hostname')->all();
            $preserved = array_values(array_filter($entries, fn ($entry) => is_array($entry)
                && isset($entry['hostname']) && ! in_array($entry['hostname'], $hostnames, true)));
            foreach ($entries as $entry) {
                if (! is_array($entry) || (! isset($entry['hostname']) && ($entry['service'] ?? null) !== 'http_status:404')) {
                    throw new CloudflareOperationException('Unrecognized catch-all ingress was not overwritten.');
                }
                $managedRoute = isset($entry['hostname']) ? $owned->firstWhere('hostname', $entry['hostname']) : null;
                if ($managedRoute !== null && (($entry['service'] ?? null) !== $managedRoute->origin
                    || ($entry['originRequest'] ?? []) !== ($managedRoute->origin_request ?? []))) {
                    throw new CloudflareOperationException('An ingress entry was changed outside this portal. It was not overwritten.');
                }
            }
            $managed = $owned->where('state', '!=', 'deleting')->map(fn ($route) => array_filter([
                'hostname' => $route->hostname, 'service' => $route->origin, 'originRequest' => $route->origin_request,
            ], fn ($value) => $value !== null && $value !== []))->all();
            $config = $remote['config'];
            $config['ingress'] = [...$managed, ...$preserved, ['service' => 'http_status:404']];
            $this->api->request('PUT', $path, ['config' => $config], true);
        });
    }

    /**
     * Resolve the one tunnel assigned to a site's immutable worker.
     *
     * @param  int|null  $workerId  The worker placement.
     * @return CloudflareDeployment The configured tunnel.
     */
    private function deployment(?int $workerId): CloudflareDeployment
    {
        $deployment = CloudflareDeployment::where('worker_key', $workerId === null ? 'default' : 'worker:'.$workerId)->first();
        if ($deployment === null || $deployment->tunnel_id === null || ! in_array($deployment->state, ['configured', 'running'], true)) {
            throw new CloudflareOperationException('Configure a managed Cloudflare tunnel for this worker before enabling automatic site domains.');
        }

        return $deployment;
    }

    /**
     * Resolve a worker without falling back when a saved connection is missing.
     *
     * @param  CloudflareDeployment  $deployment  The deployment placement.
     * @return AerisWorker The authenticated worker client.
     */
    public function worker(CloudflareDeployment $deployment): AerisWorker
    {
        if ($deployment->worker_connection_id === null) {
            return $this->defaultWorker;
        }
        $connection = WorkerConnection::findOrFail($deployment->worker_connection_id);

        return new AerisWorker($connection->url, $connection->token);
    }

    /**
     * Delete an empty owned tunnel after stopping only its managed connector.
     *
     * @param  CloudflareDeployment  $deployment  The empty tunnel.
     * @param  string  $confirmation  Its exact recorded name.
     * @return void
     */
    public function delete(CloudflareDeployment $deployment, string $confirmation): void
    {
        if ($deployment->name !== $confirmation || $deployment->routes()->exists() || $deployment->tunnel_id === null) {
            throw new CloudflareOperationException('Confirm the tunnel name and remove its routes before deleting it.');
        }
        $this->stop($deployment);
        $deployment->update(['state' => 'deleting']);
        $result = $this->api->request('DELETE', "/accounts/{$deployment->account_id}/cfd_tunnel/{$deployment->tunnel_id}", write: true);
        if (($result['id'] ?? null) !== $deployment->tunnel_id) {
            throw new CloudflareOperationException('Cloudflare did not confirm tunnel deletion. The reservation was retained.');
        }
        $deployment->deleteOrFail();
    }

    /**
     * Recover an uncertain create by its unique recorded name without creating a duplicate.
     *
     * @param  CloudflareDeployment  $deployment  The unresolved reservation.
     * @return void
     */
    public function recover(CloudflareDeployment $deployment): void
    {
        if ($deployment->tunnel_id !== null) {
            throw new CloudflareOperationException('This tunnel already has a remote identifier.');
        }
        $matches = $this->api->request('GET', "/accounts/{$deployment->account_id}/cfd_tunnel", ['name' => $deployment->name, 'is_deleted' => 'false']);
        if (count($matches) !== 1 || ($matches[0]['name'] ?? null) !== $deployment->name) {
            throw new CloudflareOperationException('Cloudflare did not return exactly one matching tunnel. Inspect the reservation before retrying.');
        }
        $id = $this->api->identifier($matches[0]['id'] ?? null, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        $deployment->update(['tunnel_id' => $id, 'state' => 'configured', 'error' => null]);
    }
}
