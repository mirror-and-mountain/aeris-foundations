<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareHostnameConflict;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Sites\Services\EnvironmentHostnames;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class CloudflareRouting
{
    /**
     * Check destination routing prerequisites before any migration source is paused.
     *
     * @param  array<int, array<string, mixed>>  $snapshots  Retained source ownership.
     * @param  int  $workerId  Destination placement.
     * @return void
     */
    public function prepareSiteMoveRoutes(array $snapshots, int $workerId): void
    {
        if ($snapshots === []) {
            return;
        }
        $this->api->token(true);
        $this->assertSourceRoutes($snapshots);
        $this->ensureWorkerTunnel($workerId);
        $target = $this->deployment($workerId);
        foreach (array_unique(array_column($snapshots, 'cloudflare_deployment_id')) as $id) {
            $source = CloudflareDeployment::findOrFail($id);
            if ($source->account_id !== $target->account_id || $source->zone_id !== $target->zone_id
                || ! in_array($source->state, ['configured', 'running'], true)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.both-migration-tunnels-must-be-settled-in'));
            }
        }
        $status = $this->worker($target)->connectorStatus();
        if (! $status['running'] || $status['tunnel_id'] !== $target->tunnel_id) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.start-the-destination-managed-connector-before-moving'));
        }
    }

    /**
     * Confirm source routing is intact before releasing an inspected failed migration.
     *
     * @param  array<int, array<string, mixed>>  $snapshots  Original managed route ownership.
     * @return void
     */
    public function assertSourceRoutes(array $snapshots): void
    {
        foreach ($snapshots as $snapshot) {
            $route = CloudflareRoute::findOrFail($snapshot['id']);
            if ($route->cloudflare_deployment_id !== $snapshot['cloudflare_deployment_id'] || $route->origin !== $snapshot['origin']
                || $route->dns_id !== $snapshot['dns_id'] || $route->state !== 'configured') {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.restore-the-original-routing-before-releasing-this'));
            }
            $deployment = $route->deployment;
            $config = $this->api->request('GET', "/accounts/{$deployment->account_id}/cfd_tunnel/{$deployment->tunnel_id}/configurations");
            $entries = collect($config['config']['ingress'] ?? [])->where('hostname', $snapshot['hostname']);
            if ($entries->count() !== 1 || ($entries->first()['service'] ?? null) !== $snapshot['origin']
                || ($entries->first()['originRequest'] ?? []) !== ($snapshot['origin_request'] ?? [])) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-original-ingress-has-not-been-restored'));
            }
            if ($snapshot['kind'] === 'site') {
                $id = $this->api->identifier($snapshot['dns_id'], '/\A[a-f0-9]{32}\z/i');
                $dns = $this->api->request('GET', '/zones/'.$route->dnsZoneId()."/dns_records/$id");
                if (($dns['id'] ?? null) !== $id || ($dns['name'] ?? null) !== $snapshot['hostname']
                    || ($dns['type'] ?? null) !== 'CNAME' || ($dns['proxied'] ?? null) !== true
                    || ($dns['content'] ?? null) !== $deployment->tunnel_id.'.cfargotunnel.com'
                    || ($dns['comment'] ?? null) !== 'aeris:'.$this->api->setting('instance_id').':route:'.$route->id) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-original-dns-routing-has-not-been'));
                }
            }
        }
    }

    /**
     * Move only retained, portal-owned site routes after every destination is restored.
     *
     * @param  array<int, array<string, mixed>>  $snapshots  Immutable source route ownership.
     * @param  int  $workerId  Confirmed destination worker.
     * @param  array<int, int>  $ports  Restored ports keyed by environment ID.
     * @return void
     */
    public function moveSiteRoutes(array $snapshots, int $workerId, array $ports): void
    {
        if ($snapshots === []) {
            return;
        }
        $destination = $this->deployment($workerId);
        $sourceIds = array_unique(array_column($snapshots, 'cloudflare_deployment_id'));
        if (count($sourceIds) !== 1 || $sourceIds[0] === $destination->id) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-migration-routes-do-not-belong-to'));
        }
        DB::transaction(function () use ($snapshots, $destination, $sourceIds, $ports): void {
            $deployments = CloudflareDeployment::whereIn('id', [$sourceIds[0], $destination->id])->orderBy('id')->lockForUpdate()->get();
            $source = $deployments->firstWhere('id', $sourceIds[0]);
            $target = $deployments->firstWhere('id', $destination->id);
            if (! $source || ! $target || $source->account_id !== $target->account_id || $source->zone_id !== $target->zone_id
                || ! in_array($source->state, ['configured', 'running'], true) || ! in_array($target->state, ['configured', 'running'], true)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.both-migration-tunnels-must-be-settled-in'));
            }
            $routes = CloudflareRoute::whereIn('id', array_column($snapshots, 'id'))->orderBy('id')->lockForUpdate()->get();
            $dns = [];
            foreach ($snapshots as $snapshot) {
                $route = $routes->firstWhere('id', $snapshot['id']);
                $port = $ports[$snapshot['site_environment_id']] ?? null;
                if (! $route || ! is_int($port) || $port < 1024 || $port > 65535
                    || $route->hostname !== $snapshot['hostname'] || $route->kind !== $snapshot['kind']
                    || $route->site_environment_id !== $snapshot['site_environment_id'] || $route->dns_id !== $snapshot['dns_id']
                    || ! in_array($route->cloudflare_deployment_id, [$source->id, $target->id], true)
                    || $route->origin !== ($route->cloudflare_deployment_id === $source->id ? $snapshot['origin'] : 'http://localhost:'.$port)
                    || $route->state !== 'configured') {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.a-migration-route-changed-inspect-it-before'));
                }
                if ($snapshot['kind'] === 'site') {
                    $id = $this->api->identifier($snapshot['dns_id'], '/\A[a-f0-9]{32}\z/i');
                    $remote = $this->api->request('GET', '/zones/'.$route->dnsZoneId()."/dns_records/$id");
                    $marker = 'aeris:'.$this->api->setting('instance_id').':route:'.$route->id;
                    if (($remote['id'] ?? null) !== $id || ($remote['name'] ?? null) !== $snapshot['hostname']
                        || ($remote['type'] ?? null) !== 'CNAME' || ($remote['comment'] ?? null) !== $marker
                        || ($remote['proxied'] ?? null) !== true
                        || ! in_array($remote['content'] ?? null, [$source->tunnel_id.'.cfargotunnel.com', $target->tunnel_id.'.cfargotunnel.com'], true)) {
                        throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-migration-dns-record-is-no-longer'));
                    }
                    $dns[$route->id] = $remote;
                }
            }
            $sourceConfig = $this->migrationIngress($source, $snapshots, $ports, false);
            $targetConfig = $this->migrationIngress($target, $snapshots, $ports, true);
            $this->writeMigrationIngress($target, $targetConfig);
            foreach ($dns as $routeId => $remote) {
                $route = $routes->firstWhere('id', $routeId);
                $expected = $target->tunnel_id.'.cfargotunnel.com';
                if ($remote['content'] !== $expected) {
                    $data = array_intersect_key($remote, array_flip(['type', 'name', 'content', 'proxied', 'ttl', 'comment', 'tags', 'settings']));
                    $data['content'] = $expected;
                    $remote = $this->api->request('PUT', '/zones/'.$route->dnsZoneId()."/dns_records/{$remote['id']}", $data, true);
                }
                if (($remote['id'] ?? null) !== $route->dns_id || ($remote['name'] ?? null) !== $route->hostname
                    || ($remote['content'] ?? null) !== $expected || ($remote['type'] ?? null) !== 'CNAME'
                    || ($remote['proxied'] ?? null) !== true || ($remote['comment'] ?? null) !== 'aeris:'.$this->api->setting('instance_id').':route:'.$route->id) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-migration-dns-change-was-not-confirmed'));
                }
            }
            $this->writeMigrationIngress($source, $sourceConfig);
            foreach ($snapshots as $snapshot) {
                $routes->firstWhere('id', $snapshot['id'])->update(['cloudflare_deployment_id' => $target->id,
                    'origin' => 'http://localhost:'.$ports[$snapshot['site_environment_id']], 'error' => null]);
            }
        });
    }

    /**
     * Prepare a migration configuration while accepting only its own idempotent changes.
     *
     * @param  CloudflareDeployment  $deployment  Locked source or destination tunnel.
     * @param  array<int, array<string, mixed>>  $snapshots  Retained source ownership.
     * @param  array<int, int>  $ports  Confirmed destination ports.
     * @param  bool  $destination  Whether to add the restored ingress entries.
     * @return array<string, mixed> Configuration preserving unrelated routes.
     */
    private function migrationIngress(CloudflareDeployment $deployment, array $snapshots, array $ports, bool $destination): array
    {
        $remote = $this->api->request('GET', "/accounts/{$deployment->account_id}/cfd_tunnel/{$deployment->tunnel_id}/configurations");
        if (($remote['config'] ?? null) === null && ($remote['version'] ?? null) === 0
            && ($remote['tunnel_id'] ?? null) === $deployment->tunnel_id && ($remote['source'] ?? null) === 'cloudflare') {
            $config = [];
        } elseif (is_array($remote['config'] ?? null)) {
            $config = $remote['config'];
        } else {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-migration-tunnel-configuration-is-invalid'));
        }
        $entries = $config['ingress'] ?? [];
        if (! is_array($entries) || ! array_is_list($entries)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-migration-ingress-entries-are-invalid'));
        }
        $moving = collect($snapshots)->keyBy('hostname');
        $owned = $deployment->routes()->get()->keyBy('hostname');
        $preserved = [];
        $seen = [];
        foreach ($entries as $entry) {
            if (! is_array($entry) || (! isset($entry['hostname']) && ($entry['service'] ?? null) !== 'http_status:404')) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.an-unrecognized-catch-all-route-was-not'));
            }
            $hostname = $entry['hostname'] ?? null;
            if ($hostname === null) {
                continue;
            }
            if (! is_string($hostname) || isset($seen[$hostname])) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.duplicate-or-invalid-migration-hostnames-require-inspection'));
            }
            $seen[$hostname] = true;
            $snapshot = $moving->get($hostname);
            $route = $owned->get($hostname);
            if ($snapshot !== null) {
                $origin = $destination ? 'http://localhost:'.$ports[$snapshot['site_environment_id']] : $snapshot['origin'];
                if (($entry['service'] ?? null) !== $origin || ($entry['originRequest'] ?? []) !== ($snapshot['origin_request'] ?? [])) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.a-migration-ingress-entry-changed-outside-this'));
                }
            } elseif ($route !== null) {
                if (($entry['service'] ?? null) !== $route->origin || ($entry['originRequest'] ?? []) !== ($route->origin_request ?? [])) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.an-unrelated-managed-ingress-entry-changed-outside'));
                }
            } else {
                $preserved[] = $entry;
            }
        }
        $managed = $owned->reject(fn ($route) => $moving->has($route->hostname) || in_array($route->state, ['deleting', 'cleanup_deleting'], true))
            ->map(fn ($route) => array_filter(['hostname' => $route->hostname, 'service' => $route->origin, 'originRequest' => $route->origin_request],
                fn ($value) => $value !== null && $value !== []))->values()->all();
        if ($destination) {
            foreach ($snapshots as $snapshot) {
                $managed[] = array_filter(['hostname' => $snapshot['hostname'],
                    'service' => 'http://localhost:'.$ports[$snapshot['site_environment_id']], 'originRequest' => $snapshot['origin_request']],
                    fn ($value) => $value !== null && $value !== []);
            }
        }
        $config['ingress'] = [...$managed, ...$preserved, ['service' => 'http_status:404']];

        return $config;
    }

    /**
     * Confirm the complete configuration after a possibly interrupted provider write.
     *
     * @param  CloudflareDeployment  $deployment  Locked managed tunnel.
     * @param  array<string, mixed>  $config  Validated migration configuration.
     * @return void
     */
    private function writeMigrationIngress(CloudflareDeployment $deployment, array $config): void
    {
        $path = "/accounts/{$deployment->account_id}/cfd_tunnel/{$deployment->tunnel_id}/configurations";
        $this->api->request('PUT', $path, ['config' => $config], true);
        $confirmed = $this->api->request('GET', $path);
        if (($confirmed['config'] ?? null) !== $config) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-configuration-change-was-not-confirmed'));
        }
    }

    /**
     * Create the service with its dependencies.
     *
     * @param  CloudflareApi  $api
     * @return void
     */
    public function __construct(private CloudflareApi $api) {}

    /**
     * Reserve and create a separate portal-owned tunnel without importing existing tunnels.
     *
     * @param  int  $workerId  The registered worker.
     * @return CloudflareDeployment The durable resource reservation.
     */
    public function create(int $workerId): CloudflareDeployment
    {
        $account = $this->api->identifier($this->api->setting('account_id'), '/\A[a-f0-9]{32}\z/i');
        $zone = $this->api->identifier($this->api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i');
        $this->api->token(true);
        $key = 'worker:'.$workerId;
        $record = DB::connection()->transaction(function () use ($key, $workerId, $account, $zone): CloudflareDeployment {
            WorkerConnection::lockForUpdate()->findOrFail($workerId);
            if (CloudflareDeployment::where('worker_key', $key)->lockForUpdate()->exists()) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.this-worker-already-has-a-managed-tunnel'));
            }

            return CloudflareDeployment::create([
                'worker_key' => $key, 'worker_connection_id' => $workerId,
                'account_id' => $account, 'zone_id' => $zone,
                'name' => 'aeris-'.Str::uuid(), 'state' => 'creating',
            ]);
        });

        return $this->createRemote($record);
    }

    /**
     * Create the provider tunnel for a reservation in the creating state, leaving it uncertain on failure.
     *
     * @param  CloudflareDeployment  $record  The reservation with its unique name.
     * @return CloudflareDeployment The configured reservation.
     */
    private function createRemote(CloudflareDeployment $record): CloudflareDeployment
    {
        try {
            $result = $this->api->request('POST', "/accounts/{$record->account_id}/cfd_tunnel", ['name' => $record->name, 'config_src' => 'cloudflare'], true);
            $id = $this->api->identifier($result['id'] ?? null, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
            if (($result['name'] ?? null) !== $record->name) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.cloudflare-returned-a-different-tunnel-inspect-the'));
            }
            $record->update(['tunnel_id' => $id, 'state' => 'configured', 'error' => null]);
        } catch (RuntimeException $exception) {
            $record->update(['state' => 'uncertain', 'error' => $exception->getMessage()]);
            throw $exception;
        }

        return $record;
    }

    /**
     * Restore a worker's routing: replace a tunnel deleted outside Aeris, restart its connector, rebuild ingress and repoint owned DNS.
     *
     * Each step is idempotent, so an interrupted repair can be run again to finish.
     *
     * @param  CloudflareDeployment  $deployment  The worker's recorded tunnel.
     * @return array{replaced: bool, restored: int, failed: int} Whether a new tunnel was created and the route outcomes.
     */
    public function repair(CloudflareDeployment $deployment): array
    {
        $this->api->token(true);
        $deployment = CloudflareDeployment::findOrFail($deployment->id);
        if ($deployment->tunnel_id === null || ! in_array($deployment->state, ['configured', 'running'], true)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.resolve-the-current-tunnel-operation-before-changing-its-connector'));
        }
        if ($deployment->account_id !== $this->api->identifier($this->api->setting('account_id'), '/\A[a-f0-9]{32}\z/i')
            || $deployment->zone_id !== $this->api->identifier($this->api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i')) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-worker-tunnel-belongs-to-a-different'));
        }
        $replaced = $this->api->tunnelPresence($deployment->account_id, $deployment->tunnel_id) !== 'active';
        if ($replaced) {
            $deployment = $this->replaceTunnel($deployment);
        }
        $status = $this->worker($deployment)->connectorStatus();
        if ($status['tunnel_id'] !== null && $status['tunnel_id'] !== $deployment->tunnel_id) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-worker-reports-a-different-connector-inspect'));
        }
        if (! $status['running']) {
            $this->start($deployment);
        }
        $deployment = $deployment->fresh();
        $this->ingress($deployment);
        $restored = $failed = 0;
        foreach ($deployment->routes()->whereNotIn('state', ['deleting', 'cleanup_deleting'])->get() as $route) {
            try {
                if ($route->kind === 'custom') {
                    $this->reconcileCustomHost($route);
                } else {
                    $this->repointDns($route, $deployment);
                    $this->reconcile($route);
                }
                $restored++;
            } catch (RuntimeException $exception) {
                report($exception);
                $failed++;
            }
        }
        if ($failed === 0) {
            CloudflareDeployment::whereKey($deployment->id)->where('tunnel_id', $deployment->tunnel_id)->update(['error' => null]);
        }

        return ['replaced' => $replaced, 'restored' => $restored, 'failed' => $failed];
    }

    /**
     * Release the worker's connector for a missing tunnel and create a fresh portal-owned tunnel in its place.
     *
     * @param  CloudflareDeployment  $deployment  The reservation whose provider tunnel is gone.
     * @return CloudflareDeployment The reservation pointing at the new tunnel.
     */
    private function replaceTunnel(CloudflareDeployment $deployment): CloudflareDeployment
    {
        $old = $deployment->tunnel_id;
        $worker = $this->worker($deployment);
        $status = $worker->connectorStatus();
        if ($status['tunnel_id'] !== null && $status['tunnel_id'] !== $old) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-worker-reports-a-different-connector-inspect'));
        }
        if ($status['tunnel_id'] === $old) {
            if ($status['running'] || $status['enabled'] !== false) {
                $worker->stopConnector($old);
            }
            $worker->forgetConnector($old);
        }
        $name = 'aeris-'.Str::uuid();
        $updated = CloudflareDeployment::whereKey($deployment->id)->where('tunnel_id', $old)->whereIn('state', ['configured', 'running'])
            ->update(['tunnel_id' => null, 'name' => $name, 'state' => 'creating', 'error' => null]);
        if ($updated !== 1) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-reservation-changed-during-the-operation'));
        }

        return $this->createRemote($deployment->fresh());
    }

    /**
     * Point this route's own DNS record at the current tunnel after a replacement.
     *
     * @param  CloudflareRoute  $route  The managed route.
     * @param  CloudflareDeployment  $deployment  The route's current tunnel.
     * @return void
     */
    private function repointDns(CloudflareRoute $route, CloudflareDeployment $deployment): void
    {
        $marker = 'aeris:'.$this->api->setting('instance_id').':route:'.$route->id;
        $target = $deployment->tunnel_id.'.cfargotunnel.com';
        $dnsPath = '/zones/'.$route->dnsZoneId().'/dns_records';
        foreach ($this->api->request('GET', $dnsPath, ['name' => $route->hostname]) as $record) {
            if (! is_array($record) || ($record['name'] ?? null) !== $route->hostname || ($record['comment'] ?? null) !== $marker
                || ($record['type'] ?? null) !== 'CNAME' || ! is_string($record['content'] ?? null)
                || $record['content'] === $target || ! str_ends_with($record['content'], '.cfargotunnel.com')) {
                continue;
            }
            $id = $this->api->identifier($record['id'] ?? null, '/\A[a-f0-9]{32}\z/i');
            $this->api->request('PATCH', "$dnsPath/$id", ['content' => $target], true);
        }
    }

    /**
     * Start only the worker's portal-managed connector using its private token file.
     *
     * @param  CloudflareDeployment  $deployment  The owned tunnel.
     * @return void
     */
    public function start(CloudflareDeployment $deployment): void
    {
        $deployment = $this->beginConnectorOperation($deployment, 'starting');
        try {
            $token = $this->api->tunnelToken($deployment->account_id, $deployment->tunnel_id);
            $this->worker($deployment)->configureConnector($deployment->tunnel_id, $token);
        } catch (RuntimeException $exception) {
            CloudflareDeployment::whereKey($deployment->id)->where('state', 'starting')
                ->update(['error' => Copy::text('messages.cloudflare.routing.service.connector-startup-could-not-be-confirmed-stop')]);
            throw $exception;
        }
        $this->finishConnectorOperation($deployment, 'starting', 'running');
    }

    /**
     * Stop this managed connector without touching manually launched cloudflared processes.
     *
     * @param  CloudflareDeployment  $deployment  The owned tunnel.
     * @return void
     */
    public function stop(CloudflareDeployment $deployment): void
    {
        $deployment = $this->beginConnectorOperation($deployment, 'stopping');
        try {
            $this->worker($deployment)->stopConnector($deployment->tunnel_id);
        } catch (RuntimeException $exception) {
            CloudflareDeployment::whereKey($deployment->id)->where('state', 'stopping')
                ->update(['error' => Copy::text('messages.cloudflare.routing.service.connector-stop-could-not-be-confirmed-stop')]);
            throw $exception;
        }
        $this->finishConnectorOperation($deployment, 'stopping', 'configured');
    }

    /**
     * Fence connector mutations before making a worker request.
     *
     * @param  CloudflareDeployment  $deployment  The expected tunnel.
     * @param  string  $operation  The pending operation state.
     * @return CloudflareDeployment The locked and reserved tunnel.
     */
    private function beginConnectorOperation(CloudflareDeployment $deployment, string $operation): CloudflareDeployment
    {
        return DB::transaction(function () use ($deployment, $operation): CloudflareDeployment {
            $current = CloudflareDeployment::lockForUpdate()->findOrFail($deployment->id);
            if ($current->tunnel_id === null || ! in_array($current->state, ['configured', 'running'], true)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.resolve-the-current-tunnel-operation-before-changing-its-connector'));
            }
            $current->update(['state' => $operation, 'error' => null]);

            return $current;
        });
    }

    /**
     * Confirm a fenced connector mutation without overwriting a replacement operation.
     *
     * @param  CloudflareDeployment  $deployment  The reserved tunnel.
     * @param  string  $operation  The expected pending state.
     * @param  string  $state  The confirmed state.
     * @return void
     */
    private function finishConnectorOperation(CloudflareDeployment $deployment, string $operation, string $state): void
    {
        $updated = CloudflareDeployment::whereKey($deployment->id)->where('tunnel_id', $deployment->tunnel_id)
            ->where('state', $operation)->update(['state' => $state, 'error' => null]);
        if ($updated !== 1) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-reservation-changed-during-the-operation'));
        }
    }

    /**
     * Create and start the selected worker's managed tunnel when needed.
     *
     * @param  int  $workerId  The registered worker.
     * @return void
     */
    public function ensureWorkerTunnel(int $workerId): void
    {
        if (! $this->api->automaticDomains()) {
            return;
        }
        $connection = WorkerConnection::findOrFail($workerId);
        $status = AerisWorker::forConnection($connection)->connectorStatus();
        if (! $status['available']) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.install-cloudflared-on-the-selected-worker-before'));
        }
        $deployment = CloudflareDeployment::where('worker_key', 'worker:'.$workerId)->first();
        if ($deployment === null) {
            if ($status['running'] || $status['tunnel_id'] !== null) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-worker-already-has-a-managed-connector'));
            }
            $deployment = $this->create($workerId);
        }
        if ($deployment->tunnel_id === null || ! in_array($deployment->state, ['configured', 'running'], true)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.resolve-the-existing-managed-tunnel-reservation-before'));
        }
        if ($deployment->account_id !== $this->api->identifier($this->api->setting('account_id'), '/\A[a-f0-9]{32}\z/i')
            || $deployment->zone_id !== $this->api->identifier($this->api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i')) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-worker-tunnel-belongs-to-a-different'));
        }
        if ($status['tunnel_id'] !== null && $status['tunnel_id'] !== $deployment->tunnel_id) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-worker-connector-belongs-to-a-different'));
        }
        if ($status['running'] && $status['tunnel_id'] !== $deployment->tunnel_id) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-worker-did-not-identify-its-running'));
        }
        $this->assertTunnelExists($deployment);
        if (! $status['running']) {
            $this->start($deployment);
        }
    }

    /**
     * Confirm the recorded tunnel still exists in Cloudflare before routes depend on it.
     *
     * @param  CloudflareDeployment  $deployment  The worker's recorded tunnel.
     * @return void
     */
    private function assertTunnelExists(CloudflareDeployment $deployment): void
    {
        if ($this->api->tunnelPresence($deployment->account_id, $deployment->tunnel_id) !== 'active') {
            $message = Copy::text('messages.cloudflare.routing.service.the-worker-tunnel-is-missing-in-cloudflare');
            CloudflareDeployment::whereKey($deployment->id)->update(['error' => $message]);
            throw new CloudflareOperationException($message);
        }
    }

    /**
     * Generate an optional default hostname before WordPress is provisioned.
     *
     * @param  string  $slug  The stable theme slug.
     * @param  string  $environment  The environment name.
     * @param  int|null  $workerId  The site's fixed worker.
     * @return string|null The HTTPS origin, when automatic routing is enabled.
     */
    public function siteUrl(string $slug, string $environment, ?int $workerId, ?string $zoneId = null): ?string
    {
        if (! $this->api->automaticDomains()) {
            return null;
        }
        if ($workerId === null) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.this-site-has-no-assigned-worker'));
        }
        if (! $this->api->workerDomains($workerId)) {
            return null;
        }

        return $this->automaticSiteUrl($slug, $environment, $zoneId);
    }

    /**
     * Validate a prospective automatic hostname before preparing a worker.
     *
     * @param  string  $slug  The stable theme slug.
     * @param  string  $environment  The environment name.
     * @return string|null The HTTPS origin when automatic routing is enabled.
     */
    public function automaticSiteUrl(string $slug, string $environment, ?string $zoneId = null): ?string
    {
        if (! $this->api->automaticDomains()) {
            return null;
        }
        $zone = $zoneId === null ? $this->api->setting('zone_name') : app(CloudflareZones::class)->name($zoneId);
        if (! is_string($zone) || $zone === '') {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.test-and-save-the-cloudflare-zone-id'));
        }
        try {
            $host = app(EnvironmentHostnames::class)->forSite($slug, $environment, $zone);
        } catch (InvalidArgumentException $exception) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.automatic-domains-require-a-dns-compatible-theme'), previous: $exception);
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
        $zoneId = $environment->site->cloudflare_zone_id;
        $expected = $this->siteUrl($environment->site->slug, $environment->name, $environment->worker_connection_id, $zoneId);
        if ($expected === null) {
            return;
        }
        if ($environment->url !== $expected || ! $environment->worker_claim_confirmed) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-confirmed-worker-url-does-not-match'));
        }
        $deployment = $this->deployment($environment->worker_connection_id);
        $route = $this->reserve($deployment, parse_url($expected, PHP_URL_HOST), 'http://localhost:'.$environment->port, 'site', $environment->id, zoneId: $zoneId);
        $this->reconcile($route);
        app(CloudflareEditorAccess::class)->provisionSSH($environment, AerisWorker::forConnection(WorkerConnection::findOrFail($environment->worker_connection_id)));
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
    public function reserve(CloudflareDeployment $deployment, string $hostname, string $origin, string $kind, ?int $environmentId = null, array $originRequest = [], ?string $zoneId = null): CloudflareRoute
    {
        if (! app(EnvironmentHostnames::class)->validBaseDomain($hostname) || $deployment->tunnel_id === null) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.a-valid-hostname-and-configured-tunnel-are'));
        }
        $dnsZone = $zoneId ?? $deployment->zone_id;
        $zone = $this->api->request('GET', "/zones/$dnsZone");
        if (($zone['id'] ?? null) !== $dnsZone || ($zone['account']['id'] ?? null) !== $deployment->account_id
            || ! is_string($zone['name'] ?? null)
            || ($hostname !== $zone['name'] && ! str_ends_with($hostname, '.'.$zone['name']))) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-hostname-must-belong-to-the-configured'));
        }

        return $this->reserveRoute($deployment, $hostname, $origin, $kind, $environmentId, $originRequest, $zoneId);
    }

    /**
     * Reserve a verified customer hostname for ingress without managing its DNS.
     *
     * @param  SiteEnvironment  $environment  The selected environment.
     * @param  string  $hostname  The verified customer hostname.
     * @return CloudflareRoute The portal-owned ingress reservation.
     */
    public function reserveCustomHost(SiteEnvironment $environment, string $hostname): CloudflareRoute
    {
        if (! app(EnvironmentHostnames::class)->validBaseDomain($hostname)
            || ! $environment->worker_claim_confirmed || $environment->worker_deletion_pending
            || $environment->worker_action_pending || $environment->status !== 'ready'
            || ! is_int($environment->port) || $environment->port < 1024 || $environment->port > 65535) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.a-verified-hostname-and-a-ready-confirmed'));
        }
        $deployment = $this->deployment($environment->worker_connection_id);

        return $this->reserveRoute($deployment, $hostname, 'http://localhost:'.$environment->port, 'custom', $environment->id, []);
    }

    /**
     * Reconcile a customer hostname's tunnel ingress without changing customer DNS.
     *
     * @param  CloudflareRoute  $route  The reserved custom-hostname route.
     * @return void
     */
    public function reconcileCustomHost(CloudflareRoute $route): void
    {
        try {
            DB::transaction(function () use ($route): void {
                if ($route->site_environment_id !== null) {
                    $environment = SiteEnvironment::lockForUpdate()->findOrFail($route->site_environment_id);
                    if ($environment->worker_deletion_pending || str_starts_with($environment->worker_action_pending ?? '', 'cleanup:')
                        || EnvironmentDeletionCleanup::isLocalMigration($environment)) {
                        throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-environment-is-being-deleted'));
                    }
                }
                $deployment = CloudflareDeployment::lockForUpdate()->findOrFail($route->cloudflare_deployment_id);
                $current = CloudflareRoute::lockForUpdate()->findOrFail($route->id);
                if ($current->kind !== 'custom' || $current->state === 'deleting') {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.this-is-not-an-active-custom-hostname'));
                }
                $this->ingress($deployment);
                $current->update(['state' => 'configured', 'error' => null]);
            });
        } catch (CloudflareOperationException $exception) {
            CloudflareRoute::whereKey($route->id)->where('kind', 'custom')->where('state', '!=', 'deleting')
                ->update(['state' => 'error', 'error' => $exception->getMessage()]);
            throw $exception;
        }
    }

    /**
     * Reserve a route without adopting an existing hostname reservation.
     *
     * @param  CloudflareDeployment  $deployment  The selected worker tunnel.
     * @param  string  $hostname  The route hostname.
     * @param  string  $origin  The worker-local origin.
     * @param  string  $kind  The route type.
     * @param  int|null  $environmentId  The target environment.
     * @param  array<string, string>  $originRequest  Verified TLS options.
     * @return CloudflareRoute The reserved route.
     */
    private function reserveRoute(CloudflareDeployment $deployment, string $hostname, string $origin, string $kind, ?int $environmentId, array $originRequest, ?string $zoneId = null): CloudflareRoute
    {
        return DB::connection()->transaction(function () use ($deployment, $hostname, $origin, $kind, $environmentId, $originRequest, $zoneId): CloudflareRoute {
            if ($environmentId !== null) {
                $environment = SiteEnvironment::lockForUpdate()->findOrFail($environmentId);
                if ($environment->worker_deletion_pending || str_starts_with($environment->worker_action_pending ?? '', 'cleanup:')
                    || EnvironmentDeletionCleanup::isLocalMigration($environment)) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.resolve-the-environment-operation-before-reserving-a'));
                }
            }
            $current = CloudflareDeployment::lockForUpdate()->findOrFail($deployment->id);
            if ($current->tunnel_id !== $deployment->tunnel_id || ! in_array($current->state, ['configured', 'running'], true)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.resolve-the-current-tunnel-operation-before-reserving'));
            }
            $existing = CloudflareRoute::where('hostname', $hostname)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->cloudflare_deployment_id !== $deployment->id || $existing->site_environment_id !== $environmentId
                    || $existing->kind !== $kind || $existing->origin !== $origin
                    || $existing->dnsZoneId() !== ($zoneId ?? $deployment->zone_id)) {
                    throw new CloudflareHostnameConflict(Copy::text('messages.cloudflare.routing.service.this-hostname-is-already-reserved-for-a'));
                }

                return $existing;
            }

            return $deployment->routes()->create([
                'site_environment_id' => $environmentId, 'kind' => $kind, 'hostname' => $hostname,
                'origin' => $origin, 'origin_request' => $originRequest, 'state' => 'pending', 'zone_id' => $zoneId,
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
        try {
            DB::transaction(function () use ($route): void {
                if ($route->site_environment_id !== null) {
                    $environment = SiteEnvironment::lockForUpdate()->findOrFail($route->site_environment_id);
                    if ($environment->worker_deletion_pending || str_starts_with($environment->worker_action_pending ?? '', 'cleanup:')
                        || EnvironmentDeletionCleanup::isLocalMigration($environment)) {
                        throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-environment-is-being-deleted'));
                    }
                }
                $deployment = CloudflareDeployment::lockForUpdate()->findOrFail($route->cloudflare_deployment_id);
                $route = CloudflareRoute::lockForUpdate()->findOrFail($route->id);
                if ($route->kind === 'custom') {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.customer-hostname-routes-must-be-reconciled-through'));
                }
                if (in_array($route->state, ['deleting', 'cleanup_deleting'], true)) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.finish-deleting-this-route-rather-than-recreating'));
                }
                $dnsPath = '/zones/'.$route->dnsZoneId().'/dns_records';
                $records = $this->api->request('GET', $dnsPath, ['name' => $route->hostname]);
                $marker = 'aeris:'.$this->api->setting('instance_id').':route:'.$route->id;
                $owned = null;
                foreach ($records as $record) {
                    if (! is_array($record) || ($record['name'] ?? null) !== $route->hostname
                        || ($record['comment'] ?? null) !== $marker || ($record['type'] ?? null) !== 'CNAME'
                        || ($record['content'] ?? null) !== $deployment->tunnel_id.'.cfargotunnel.com') {
                        throw new CloudflareHostnameConflict(Copy::text('messages.cloudflare.routing.service.existing-dns-records-are-not-owned-by'));
                    }
                    if ($owned !== null) {
                        throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.multiple-dns-records-require-operator-inspection'));
                    }
                    $owned = $record;
                }
                $this->ingress($deployment);
                if ($owned === null) {
                    $owned = $this->api->request('POST', $dnsPath, [
                        'type' => 'CNAME', 'name' => $route->hostname,
                        'content' => $deployment->tunnel_id.'.cfargotunnel.com', 'proxied' => true, 'ttl' => 1,
                        'comment' => $marker,
                    ], true);
                }
                $id = $this->api->identifier($owned['id'] ?? null, '/\A[a-f0-9]{32}\z/i');
                if (($owned['name'] ?? null) !== $route->hostname || ($owned['content'] ?? null) !== $deployment->tunnel_id.'.cfargotunnel.com'
                    || ($owned['type'] ?? null) !== 'CNAME' || ($owned['proxied'] ?? null) !== true || ($owned['comment'] ?? null) !== $marker) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.cloudflare-returned-an-unexpected-dns-record-inspect'));
                }
                $route->update(['dns_id' => $id, 'state' => 'configured', 'error' => null]);
            });
        } catch (CloudflareOperationException $exception) {
            CloudflareRoute::whereKey($route->id)->where('kind', '!=', 'custom')->whereNotIn('state', ['deleting', 'cleanup_deleting'])
                ->update(['state' => 'error', 'error' => $exception->getMessage()]);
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
        $this->removeOwnedRoute($route, $confirmation, null);
    }

    /**
     * Remove a route while its environment is fenced for deletion.
     *
     * @param  CloudflareRoute  $route  The environment's owned route.
     * @param  string  $fence  The active deletion cleanup reservation.
     * @return void
     */
    public function removeForDeletion(CloudflareRoute $route, string $fence): void
    {
        $this->removeOwnedRoute($route, $route->hostname, $fence);
    }

    /**
     * Remove an approved migration's source route under its recovery fence.
     *
     * @param  CloudflareRoute  $route  The approved source route.
     * @param  SiteRecovery  $recovery  The locked migration snapshot.
     * @return void
     */
    public function removeForMigration(CloudflareRoute $route, SiteRecovery $recovery): void
    {
        DB::transaction(function () use ($route, $recovery): void {
            EnvironmentDeletionCleanup::assertApprovedMigration($recovery);
            $this->removeOwnedRoute($route, $route->hostname, 'recovery:'.$recovery->id, $recovery);
        });
    }

    /**
     * Remove owned DNS and ingress, preserving the worker's port guard until confirmed.
     *
     * @param  CloudflareRoute  $route  The owned route.
     * @param  string  $confirmation  The exact hostname.
     * @param  string|null  $fence  The deletion cleanup reservation, if applicable.
     * @param  SiteRecovery|null  $recovery  The approved migration, if applicable.
     * @return void
     */
    private function removeOwnedRoute(CloudflareRoute $route, string $confirmation, ?string $fence, ?SiteRecovery $recovery = null): void
    {
        if ($route->kind === 'custom') {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.delete-the-associated-custom-hostname-before-removing'));
        }
        if ($confirmation !== $route->hostname) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.confirm-the-exact-hostname-before-deleting-this'));
        }
        $route = DB::transaction(function () use ($route, $fence, $recovery): CloudflareRoute {
            $environment = $route->site_environment_id === null ? null : SiteEnvironment::lockForUpdate()->findOrFail($route->site_environment_id);
            $deployment = CloudflareDeployment::lockForUpdate()->findOrFail($route->cloudflare_deployment_id);
            $current = CloudflareRoute::lockForUpdate()->findOrFail($route->id);
            if (! in_array($deployment->state, ['configured', 'running'], true)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.resolve-the-current-tunnel-operation-before-removing'));
            }
            if ($current->kind === 'site' && CloudflareHostname::where('site_environment_id', $current->site_environment_id)
                ->where('target_hostname', $current->hostname)->exists()) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.a-prepared-custom-domain-depends-on-this'));
            }
            if ($fence !== null && ($environment === null || ($recovery === null && ! str_starts_with($fence, 'cleanup:'))
                || ($recovery !== null && ($fence !== 'recovery:'.$recovery->id
                    || ! collect($recovery->routing['routes'])->contains(fn ($item) => ($item['id'] ?? null) === $current->id)))
                || $environment->worker_action_pending !== $fence || $environment->worker_deletion_pending)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-environment-deletion-reservation-changed'));
            }
            if (($fence !== null && $current->state === 'deleting')
                || ($fence === null && $current->state === 'cleanup_deleting')) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.another-route-deletion-must-be-resolved-first'));
            }
            if ($fence === null && $environment !== null && ($environment->worker_action_pending !== null
                || $environment->worker_deletion_pending || $environment->url === 'https://'.$current->hostname
                || $environment->pending_url === 'https://'.$current->hostname)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.switch-the-environment-to-another-address-and'));
            }
            $current->update(['state' => $fence === null ? 'deleting' : 'cleanup_deleting']);

            return $current;
        });
        $deployment = $route->deployment;
        $dnsPath = '/zones/'.$route->dnsZoneId().'/dns_records';
        $records = $this->api->request('GET', $dnsPath, ['name' => $route->hostname]);
        $marker = 'aeris:'.$this->api->setting('instance_id').':route:'.$route->id;
        if (! array_is_list($records) || count($records) > 1) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.multiple-dns-records-require-inspection-before-removing'));
        }
        if ($records !== []) {
            $remote = $records[0];
            if (! is_array($remote) || ($remote['name'] ?? null) !== $route->hostname || ($remote['comment'] ?? null) !== $marker
                || ($remote['type'] ?? null) !== 'CNAME'
                || ($remote['content'] ?? null) !== $deployment->tunnel_id.'.cfargotunnel.com'
                || ($route->dns_id !== null && ($remote['id'] ?? null) !== $route->dns_id)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-dns-record-no-longer-matches-this'));
            }
            $id = $this->api->identifier($remote['id'] ?? null, '/\A[a-f0-9]{32}\z/i');
            $route->update(['dns_id' => $id]);
            $deleted = $this->api->request('DELETE', "$dnsPath/$id", write: true);
            if (($deleted['id'] ?? null) !== $id) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.dns-deletion-was-not-confirmed-inspect-the'));
            }
        }
        $this->ingress($deployment);
        if ($route->site_environment_id !== null && $route->kind === 'site') {
            $environment = SiteEnvironment::findOrFail($route->site_environment_id);
            $this->worker($deployment)->releaseManagedIngress($environment->worker_site_slug, $route->hostname);
        }
        $route->deleteOrFail();
    }

    /**
     * Remove custom-hostname ingress after its provider hostname was deleted.
     *
     * @param  CloudflareRoute  $route  The custom-hostname route.
     * @return void
     */
    public function removeCustomHost(CloudflareRoute $route): void
    {
        DB::transaction(function () use ($route): void {
            $deployment = CloudflareDeployment::lockForUpdate()->findOrFail($route->cloudflare_deployment_id);
            $current = CloudflareRoute::lockForUpdate()->findOrFail($route->id);
            if ($current->kind !== 'custom') {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.this-is-not-a-custom-hostname-route'));
            }
            $current->update(['state' => 'deleting']);
            $this->ingress($deployment);
            $current->deleteOrFail();
        });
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
            if (! in_array($current->state, ['configured', 'running'], true)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.resolve-the-current-tunnel-operation-before-changing-ingress'));
            }
            $path = "/accounts/{$current->account_id}/cfd_tunnel/{$current->tunnel_id}/configurations";
            $remote = $this->api->request('GET', $path);
            if (array_key_exists('config', $remote) && $remote['config'] === null
                && ($remote['version'] ?? null) === 0 && ($remote['tunnel_id'] ?? null) === $current->tunnel_id
                && ($remote['source'] ?? null) === 'cloudflare') {
                $config = [];
            } elseif (is_array($remote['config'] ?? null)) {
                $config = $remote['config'];
            } else {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.cloudflare-returned-an-invalid-tunnel-configuration'));
            }
            $entries = $config['ingress'] ?? [];
            if (! is_array($entries)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.cloudflare-returned-invalid-ingress-entries'));
            }
            $owned = $current->routes()->get();
            $hostnames = $owned->pluck('hostname')->all();
            $preserved = array_values(array_filter($entries, fn ($entry) => is_array($entry)
                && isset($entry['hostname']) && ! in_array($entry['hostname'], $hostnames, true)));
            foreach ($entries as $entry) {
                if (! is_array($entry) || (! isset($entry['hostname']) && ($entry['service'] ?? null) !== 'http_status:404')) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.unrecognized-catch-all-ingress-was-not-overwritten'));
                }
                $managedRoute = isset($entry['hostname']) ? $owned->firstWhere('hostname', $entry['hostname']) : null;
                if ($managedRoute !== null && (($entry['service'] ?? null) !== $managedRoute->origin
                    || ($entry['originRequest'] ?? []) !== ($managedRoute->origin_request ?? []))) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.an-ingress-entry-was-changed-outside-this'));
                }
            }
            $managed = $owned->whereNotIn('state', ['deleting', 'cleanup_deleting'])->map(fn ($route) => array_filter([
                'hostname' => $route->hostname, 'service' => $route->origin, 'originRequest' => $route->origin_request,
            ], fn ($value) => $value !== null && $value !== []))->all();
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
        if ($workerId === null) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.this-site-has-no-assigned-worker'));
        }
        $deployment = CloudflareDeployment::where('worker_key', 'worker:'.$workerId)->first();
        if ($deployment === null || $deployment->tunnel_id === null || ! in_array($deployment->state, ['configured', 'running'], true)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.configure-a-managed-cloudflare-tunnel-for-this'));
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
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.this-tunnel-has-no-assigned-worker'));
        }
        $connection = WorkerConnection::findOrFail($deployment->worker_connection_id);

        return AerisWorker::forConnection($connection);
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
        $this->api->token(true);
        $deployment = DB::transaction(function () use ($deployment, $confirmation): CloudflareDeployment {
            $current = CloudflareDeployment::lockForUpdate()->findOrFail($deployment->id);
            if ($current->name !== $confirmation || $current->routes()->exists() || $current->tunnel_id === null
                || ! in_array($current->state, ['configured', 'running'], true)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.confirm-the-tunnel-name-remove-its-routes'));
            }
            $current->update(['state' => 'deleting', 'error' => null]);

            return $current;
        });
        try {
            $this->worker($deployment)->stopConnector($deployment->tunnel_id);
            $result = $this->api->request('DELETE', "/accounts/{$deployment->account_id}/cfd_tunnel/{$deployment->tunnel_id}", write: true);
            if (($result['id'] ?? null) !== $deployment->tunnel_id) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.cloudflare-did-not-confirm-tunnel-deletion-the'));
            }
            $this->worker($deployment)->forgetConnector($deployment->tunnel_id);
        } catch (RuntimeException $exception) {
            CloudflareDeployment::whereKey($deployment->id)->where('state', 'deleting')
                ->update(['error' => Copy::text('messages.cloudflare.routing.service.tunnel-deletion-could-not-be-confirmed-stop')]);
            throw $exception;
        }
        $deleted = CloudflareDeployment::whereKey($deployment->id)->where('tunnel_id', $deployment->tunnel_id)
            ->where('state', 'deleting')->delete();
        if ($deleted !== 1) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-reservation-changed-during-deletion-inspect'));
        }
    }

    /**
     * Report whether a worker tunnel needs Check and fix: an interrupted operation, or a recorded tunnel with a known problem.
     *
     * @param  CloudflareDeployment  $deployment  The worker tunnel.
     * @param  string|null  $health  Provider health from the integration page, when read.
     * @return bool Whether the fix action applies now.
     */
    public static function needsFix(CloudflareDeployment $deployment, ?string $health = null): bool
    {
        return match ($deployment->state) {
            'uncertain' => true,
            'creating', 'starting', 'stopping', 'deleting' => self::interrupted($deployment),
            'configured', 'running' => $deployment->error !== null || in_array($health, ['missing', 'down'], true)
                || $deployment->routes()->where('state', 'error')->exists(),
            default => false,
        };
    }

    /**
     * Report whether a pending tunnel operation has finished without an outcome, so reading its state cannot race it.
     *
     * Operations run inside one web request; one that recorded a failure, or has not moved for two minutes, has ended.
     *
     * @param  CloudflareDeployment  $deployment  The worker tunnel.
     * @return bool Whether the operation was interrupted.
     */
    private static function interrupted(CloudflareDeployment $deployment): bool
    {
        return $deployment->error !== null || $deployment->updated_at === null || $deployment->updated_at->lte(now()->subMinutes(2));
    }

    /**
     * Bring a worker tunnel back to a known state with one action, then repair its connector, ingress and routes.
     *
     * Interrupted operations are settled by reading Cloudflare and the worker, never by repeating the original mutation.
     * A settled connector start or stop, a deletion and a paused disconnect cleanup are not followed by a repair,
     * so the fix never restarts a connector the operator stopped or recreates what cleanup is removing.
     *
     * @param  CloudflareDeployment  $deployment  The worker tunnel.
     * @return array{outcome: string, restored: int, failed: int} What changed, and how many routes were reconnected or still fail.
     */
    public function fix(CloudflareDeployment $deployment): array
    {
        $deployment = CloudflareDeployment::findOrFail($deployment->id);
        if (! in_array($deployment->state, ['configured', 'running'], true) && ! self::needsFix($deployment)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.tunnel-operation-in-progress'));
        }
        $cleanup = (bool) (Integration::where('provider', 'cloudflare')->first()?->settings['cleanup_pending'] ?? false);
        $outcome = match ($deployment->state) {
            'uncertain', 'creating' => $this->recover($deployment, $cleanup),
            'starting', 'stopping' => $this->recoverConnector($deployment),
            'deleting' => $this->recoverDeletion($deployment) ? 'deleted' : 'kept',
            default => null,
        };
        if ($cleanup || in_array($outcome, ['connector', 'deleted', 'forgotten', 'kept'], true)) {
            return ['outcome' => $outcome ?? 'settled', 'restored' => 0, 'failed' => 0];
        }
        $result = $this->repair($deployment);

        return ['outcome' => $outcome ?? ($result['replaced'] ? 'replaced' : 'repaired'), 'restored' => $result['restored'], 'failed' => $result['failed']];
    }

    /**
     * Settle an interrupted create by its unique name: adopt the tunnel Cloudflare has, or create it when none exists.
     *
     * Cloudflare rejects duplicate tunnel names, so creating again after an empty lookup cannot leave two tunnels.
     *
     * @param  CloudflareDeployment  $deployment  The unresolved reservation.
     * @param  bool  $cleanup  Whether a disconnect cleanup is paused, in which case a missing tunnel is forgotten instead.
     * @return string Outcome: adopted, created or forgotten.
     */
    private function recover(CloudflareDeployment $deployment, bool $cleanup): string
    {
        if ($deployment->tunnel_id !== null || ! in_array($deployment->state, ['uncertain', 'creating'], true)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.only-an-uncertain-tunnel-creation-can-be'));
        }
        $matches = $this->api->request('GET', "/accounts/{$deployment->account_id}/cfd_tunnel", ['name' => $deployment->name, 'is_deleted' => 'false']);
        if (! array_is_list($matches) || count($matches) > 1 || ($matches !== [] && ($matches[0]['name'] ?? null) !== $deployment->name)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.cloudflare-did-not-return-exactly-one-matching'));
        }
        $current = CloudflareDeployment::whereKey($deployment->id)->whereNull('tunnel_id')->where('state', $deployment->state);
        if ($matches === [] && $cleanup) {
            if ($current->delete() !== 1) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-reservation-changed-during-recovery-inspect'));
            }

            return 'forgotten';
        }
        if ($matches === []) {
            if ($current->update(['state' => 'creating', 'error' => null]) !== 1) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-reservation-changed-during-recovery-inspect'));
            }
            $this->createRemote($deployment->fresh());

            return 'created';
        }
        $id = $this->api->identifier($matches[0]['id'] ?? null, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        if ($current->update(['tunnel_id' => $id, 'state' => 'configured', 'error' => null]) !== 1) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-reservation-changed-during-recovery-inspect'));
        }

        return 'adopted';
    }

    /**
     * Settle an interrupted connector start or stop from the worker's report without repeating it.
     *
     * @param  CloudflareDeployment  $deployment  The unresolved tunnel.
     * @return string Outcome: connector.
     */
    private function recoverConnector(CloudflareDeployment $deployment): string
    {
        DB::transaction(function () use ($deployment): void {
            $current = CloudflareDeployment::lockForUpdate()->findOrFail($deployment->id);
            if ($current->tunnel_id === null || ! in_array($current->state, ['starting', 'stopping'], true)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-reservation-changed-during-recovery-inspect'));
            }
            $status = $this->worker($current)->connectorStatus();
            if (($status['tunnel_id'] !== null && $status['tunnel_id'] !== $current->tunnel_id)
                || ($status['running'] && $status['tunnel_id'] !== $current->tunnel_id)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-worker-reports-a-different-connector-inspect'));
            }
            $current->update(['state' => $status['running'] ? 'running' : 'configured', 'error' => null]);
        });

        return 'connector';
    }

    /**
     * Settle an interrupted deletion from Cloudflare and the worker without repeating it.
     *
     * @param  CloudflareDeployment  $deployment  The unresolved tunnel.
     * @return bool Whether the provider tunnel was confirmed absent and the record removed.
     */
    public function recoverDeletion(CloudflareDeployment $deployment): bool
    {
        return DB::transaction(function () use ($deployment): bool {
            $current = CloudflareDeployment::lockForUpdate()->findOrFail($deployment->id);
            if ($current->state !== 'deleting' || $current->tunnel_id === null || $current->routes()->exists()) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-reservation-changed-during-recovery-inspect'));
            }
            $matches = $this->api->request('GET', "/accounts/{$current->account_id}/cfd_tunnel",
                ['name' => $current->name, 'is_deleted' => 'false']);
            if (! array_is_list($matches) || count($matches) > 1 || ($matches !== [] && (($matches[0]['name'] ?? null) !== $current->name
                || ($matches[0]['id'] ?? null) !== $current->tunnel_id))) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.cloudflare-returned-an-unexpected-tunnel-inspect-it'));
            }
            $status = $this->worker($current)->connectorStatus();
            if (($status['tunnel_id'] !== null && $status['tunnel_id'] !== $current->tunnel_id)
                || ($status['running'] && $status['tunnel_id'] !== $current->tunnel_id)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-worker-reports-a-different-connector-inspect'));
            }
            if ($matches !== []) {
                $current->update(['state' => $status['running'] ? 'running' : 'configured', 'error' => null]);

                return false;
            }
            if ($status['running'] || ($status['tunnel_id'] !== null && $status['enabled'] !== false)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.service.the-tunnel-is-absent-but-the-worker'));
            }
            if ($status['tunnel_id'] !== null) {
                $this->worker($current)->forgetConnector($current->tunnel_id);
            }
            $current->deleteOrFail();

            return true;
        });
    }
}
