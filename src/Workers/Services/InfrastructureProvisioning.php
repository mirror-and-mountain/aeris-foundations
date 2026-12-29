<?php

namespace MM\Aeris\Workers\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureActions;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerPool;
use Symfony\Component\HttpFoundation\IpUtils;

class InfrastructureProvisioning
{
    /**
     * Expand individual hosts and inclusive ranges into a bounded, distinct address inventory.
     *
     * @param  string  $input  Whitespace-separated IPv4 hosts or start-end ranges with subnet prefixes.
     * @return array<int, string> Validated individual host addresses.
     */
    public static function expandAddresses(string $input): array
    {
        $addresses = [];
        $seen = [];
        foreach (preg_split('/\s+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $hosts = [$entry];
            if (str_contains($entry, '-')) {
                if (! preg_match('/^([0-9.]+)-([0-9.]+)\/([0-9]+)$/D', $entry, $matches)
                    || ! self::validAddress($matches[1].'/'.$matches[3])
                    || ! self::validAddress($matches[2].'/'.$matches[3])) {
                    throw ValidationException::withMessages(['automatic_addresses' => Copy::text('messages.worker-pools.automatic-addresses-invalid')]);
                }
                $start = ip2long($matches[1]);
                $end = ip2long($matches[2]);
                $shift = 32 - (int) $matches[3];
                if ($end < $start || $end - $start + 1 > 1000 - count($addresses)
                    || ($start >> $shift) !== ($end >> $shift)) {
                    throw ValidationException::withMessages(['automatic_addresses' => Copy::text('messages.worker-pools.automatic-addresses-invalid')]);
                }
                $hosts = [];
                for ($ip = $start; $ip <= $end; $ip++) {
                    $hosts[] = long2ip($ip).'/'.$matches[3];
                }
            }
            foreach ($hosts as $address) {
                $ip = explode('/', $address, 2)[0];
                if (count($addresses) >= 1000 || isset($seen[$ip]) || ! self::validAddress($address)) {
                    throw ValidationException::withMessages(['automatic_addresses' => Copy::text('messages.worker-pools.automatic-addresses-invalid')]);
                }
                $seen[$ip] = true;
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /**
     * Validate a usable private IPv4 host address with an explicit subnet prefix.
     *
     * @param  string  $address  Private address in CIDR notation.
     * @return bool Whether the address is a host inside an RFC 1918 network.
     */
    public static function validAddress(string $address): bool
    {
        [$ip, $prefix] = array_pad(explode('/', $address, 2), 2, '');
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || ! preg_match('/^([89]|[12][0-9]|30)$/D', $prefix)
            || ! IpUtils::checkIp($ip, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'])) {
            return false;
        }
        $mask = (1 << (32 - (int) $prefix)) - 1;
        $host = ip2long($ip) & $mask;

        return $host !== 0 && $host !== $mask && (int) $prefix >= (str_starts_with($ip, '10.') ? 8 : (str_starts_with($ip, '172.') ? 12 : 16));
    }

    /**
     * Record the immutable run before dispatching. In automatic mode, pick the address and
     * recheck the pool target under the same locks used by manual provisioning.
     *
     * @param  int  $poolId  Destination pool.
     * @param  InfrastructureActions  $github  GitHub App provisioning client.
     * @param  string  $operation  Preview, preflight or provision.
     * @param  int|null  $profileId  Manual profile; null uses the pool's automatic configuration.
     * @param  string|null  $address  Manual private address.
     * @return void
     */
    public function dispatch(int $poolId, InfrastructureActions $github, string $operation, ?int $profileId = null, ?string $address = null): void
    {
        $automatic = $profileId === null;
        if ($automatic && (! app(WorkerPools::class)->enabled() || WorkerPool::find($poolId)?->automatic_profile_id === null)) {
            return;
        }
        if (! Schema::hasColumn('infrastructure_runs', 'provisioning_connector_id')
            || ! Schema::hasTable('provider_size_catalog') || ! Schema::hasTable('provisioning_profile_catalog')
            || ! Schema::hasTable('provisioning_profiles') || ! Schema::hasColumn('infrastructure_runs', 'profile_payload')
            || ! Schema::hasColumn('infrastructure_runs', 'installation_policy')
            || ! Schema::hasColumn('infrastructure_runs', 'release_snapshot')
            || ! Schema::hasColumn('infrastructure_runs', 'commit_sha')
            || ! Schema::hasColumn('provisioning_profiles', 'worker_version')
            || ! Schema::hasColumn('provisioning_profiles', 'runtime_version')
            || ! Schema::hasColumn('provisioning_profiles', 'runtime_reference')
            || ! Schema::hasColumn('provisioning_profiles', 'provisioning_connector_id')) {
            abort(response(Copy::text('pages.provisioning-profiles.migration-required'), 503)->header('Content-Type', 'text/plain; charset=UTF-8'));
        }
        $provision = $operation === 'provision';
        $preflight = $operation !== 'preview';
        if ($provision) {
            $this->assertProvisioningAvailable();
        }
        $connector = $automatic ? null : $this->connector(DB::table('provisioning_profiles')->where('id', $profileId)->value('provisioning_connector_id'));
        $target = $automatic ? null : $github->target($connector);
        $id = (string) Str::uuid();
        $live = $automatic ? app(WorkerPools::class)->liveStatuses(WorkerPool::findOrFail($poolId)) : null;
        $prepared = DB::transaction(function () use ($github, $id, $poolId, $profileId, $address, $automatic, $provision, $preflight, $connector, $target, $live): ?array {
            $providerCatalog = DB::table('provider_size_catalog')->where('id', 1)->lockForUpdate()->first();
            $profileCatalog = DB::table('provisioning_profile_catalog')->where('id', 1)->lockForUpdate()->first();
            abort_unless($providerCatalog && $profileCatalog, 503);
            $pool = WorkerPool::lockForUpdate()->find($poolId);
            if ($automatic) {
                if (! $pool?->enabled || $pool->automatic_profile_id === null || ! app(WorkerPools::class)->enabled()) {
                    return null;
                }
                $report = app(WorkerPools::class)->report($pool, $live);
                if (! $report['below_target'] || $report['at_limit'] || $this->hasIncomingWorker($pool)) {
                    return null;
                }
                $profileId = $pool->automatic_profile_id;
                $address = $this->automaticAddress($pool);
            } else {
                abort_unless($pool?->enabled, 404);
            }
            $profile = DB::table('provisioning_profiles')->where('id', $profileId)->lockForUpdate()->first();
            $size = $pool->providerSize;
            $connectorId = $profile?->provisioning_connector_id === null ? null : (int) $profile->provisioning_connector_id;
            if (! $profile || ! $size || (int) $profile->provider_size_id !== $size->id || $connectorId === null
                || (int) DB::table('provisioning_connectors')->where('id', $connectorId)->value('location_id') !== $pool->location_id
                || $size->usage !== $pool->mode || ! filled($size->package_id)) {
                throw ValidationException::withMessages(['profile_id' => Copy::text('pages.provisioning-profiles.profile-unavailable')]);
            }
            if ($automatic) {
                $connector = $this->connector($connectorId);
                $target = $github->target($connector);
            } elseif ($connectorId !== $connector?->id) {
                throw ValidationException::withMessages(['profile_id' => Copy::text('pages.provisioning-profiles.connector-changed')]);
            }
            $release = ['worker_version' => $profile->worker_version, 'runtime_version' => $profile->runtime_version,
                'runtime_reference' => $profile->runtime_reference];
            if (count(array_filter($release, fn ($value) => $value !== null)) === 0) {
                $release = null;
            } elseif (! ProvisioningRelease::valid($release)) {
                throw ValidationException::withMessages(['profile_id' => Copy::text('pages.provisioning-profiles.release-invalid')]);
            }
            if ($provision) {
                $this->assertProvisionable($pool, $release, $address);
            }
            $profileSnapshot = ['schema_version' => 1, 'pool_mode' => $pool->mode,
                'system_disk_gb' => (int) $profile->system_disk_gb,
                'worker' => ['api_port' => (int) $profile->api_port, 'site_cpu_millis' => (int) $profile->site_cpu_millis,
                    'site_memory_mb' => (int) $profile->site_memory_mb, 'site_disk_mb' => (int) $profile->site_disk_mb]];
            if ($release !== null) {
                $profileSnapshot['releases'] = $release;
            }
            $inputs = [
                'environment' => $target['environment'], 'pool_id' => (string) $pool->id,
                'request_id' => $id, 'profile' => 'portal-'.$profile->id, 'pool_mode' => $pool->mode,
                'private_address' => $address, 'preflight' => $preflight ? 'true' : 'false',
                'operation' => $provision ? 'provision' : 'preview',
                'profile_json' => json_encode($profileSnapshot, JSON_THROW_ON_ERROR), 'package_id' => $size->package_id,
            ];
            $installationPolicy = [
                'schema_version' => 1,
                'site_disk_mb' => (int) $profile->site_disk_mb,
                'resources' => [
                    'cpu_millis' => (int) $profile->site_cpu_millis,
                    'memory_mb' => (int) $profile->site_memory_mb,
                    'max_environments' => 0,
                    'environment_type_limits' => [
                        'development' => $size->max_development_environments,
                        'staging' => $size->max_staging_environments,
                        'production' => $size->max_production_environments,
                    ],
                    'hosting_size_policy' => (object) [],
                ],
            ];
            DB::table('infrastructure_runs')->insert($target + [
                'profile_payload' => $inputs['profile_json'], 'profile_name' => $profile->name,
                'provider_package_id' => $inputs['package_id'],
                'installation_policy' => json_encode($installationPolicy, JSON_THROW_ON_ERROR),
                'release_snapshot' => $release === null ? null : json_encode($release, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'id' => $id, 'worker_pool_id' => $pool->id, 'provisioning_connector_id' => $connector?->id,
                'status' => 'unconfirmed', 'profile' => $inputs['profile'], 'operation' => $inputs['operation'],
                'preflight' => $preflight, 'private_address' => $address,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$inputs, $target];
        });
        if ($prepared === null) {
            return;
        }
        [$inputs, $target] = $prepared;
        $run = $github->dispatch($inputs, $target);
        DB::table('infrastructure_runs')->where('id', $id)->update(['run_id' => $run, 'status' => 'queued', 'updated_at' => now()]);
        app(AlertEvents::class)->infrastructure($id, AlertType::InfrastructureQueued);
        try {
            $commit = $github->run($run, $target)['commit'];
        } catch (ValidationException) {
            // A refresh or workflow callback can resolve the commit.
            return;
        }
        if ($commit !== null) {
            DB::table('infrastructure_runs')->where('id', $id)->whereNull('commit_sha')->update(['commit_sha' => $commit]);
        }
    }

    /**
     * Load the profile's connector.
     *
     * @param  int|null  $id  Profile's connector ID.
     * @return \stdClass The selected connector.
     */
    private function connector(?int $id): \stdClass
    {
        return ($id === null ? null : DB::table('provisioning_connectors')->find($id))
            ?? throw ValidationException::withMessages(['profile_id' => Copy::text('pages.provisioning-profiles.connector-changed')]);
    }

    /**
     * Check the existing long-running queue and installation schema before billing for a server.
     *
     * @return void
     */
    private function assertProvisioningAvailable(): void
    {
        if (! Schema::hasColumn('infrastructure_runs', 'bundle_state') || ! Schema::hasColumn('infrastructure_runs', 'worker_connection_id')) {
            abort(response(Copy::text('pages.provisioning-profiles.migration-required'), 503)->header('Content-Type', 'text/plain; charset=UTF-8'));
        }
        $queue = config('aeris.worker_bundle_queue_connection', 'database');
        $driver = config('queue.connections.'.$queue.'.driver');
        if (in_array($driver, [null, 'sync', 'null', 'deferred', 'background'], true)) {
            throw ValidationException::withMessages(['operation' => Copy::text('messages.workers.installer.actions.configure-a-durable-worker-bundle-queue-database')]);
        }
        if (in_array($driver, ['database', 'redis'], true) && (int) config('queue.connections.'.$queue.'.retry_after', 0) <= 900) {
            throw ValidationException::withMessages(['operation' => Copy::text('messages.workers.installer.actions.set-the-worker-bundle-queue-retry-after')]);
        }
    }

    /**
     * Enforce the pool's inventory limit and protect in-use addresses.
     *
     * @param  WorkerPool  $pool  Locked destination pool.
     * @param  array<string, string>|null  $release  Profile release selection.
     * @param  string  $address  Private address with prefix.
     * @return void
     */
    private function assertProvisionable(WorkerPool $pool, ?array $release, string $address): void
    {
        if ($release === null) {
            throw ValidationException::withMessages(['profile_id' => Copy::text('pages.infrastructure-runs.release-required')]);
        }
        $pending = $this->pendingProvisionRuns()->where('worker_pool_id', $pool->id)->get(['id'])->count();
        if ($pool->workers()->count() + $pending >= $pool->maximum_workers) {
            throw ValidationException::withMessages(['operation' => Copy::text('pages.infrastructure-runs.pool-full')]);
        }
        $ip = explode('/', $address, 2)[0];
        if ($this->registeredAddress($ip) || $this->pendingProvisionRuns()->where('private_address', 'like', $ip.'/%')->exists()) {
            throw ValidationException::withMessages(['private_address' => Copy::text('pages.infrastructure-runs.address-in-use')]);
        }
    }

    /**
     * Select recent provision runs that may still produce a worker.
     *
     * @return Builder
     */
    private function pendingProvisionRuns(): Builder
    {
        return DB::table('infrastructure_runs')->where('operation', 'provision')->whereNull('worker_connection_id')
            ->whereNotIn('status', ['failure', 'cancelled', 'timed_out', 'startup_failure', 'skipped', 'stale'])
            ->where('bundle_state', '!=', 'failed')
            ->where('created_at', '>', now()->subHours(2))
            ->lockForUpdate();
    }

    /**
     * Avoid stacking automatic requests while a recent worker is still being prepared.
     *
     * @param  WorkerPool  $pool  Locked destination pool.
     * @return bool Whether another provisioning run may fill the gap.
     */
    private function hasIncomingWorker(WorkerPool $pool): bool
    {
        if ($this->pendingProvisionRuns()->where('worker_pool_id', $pool->id)->exists()) {
            return true;
        }
        $installing = DB::table('infrastructure_runs')->where('worker_pool_id', $pool->id)->where('operation', 'provision')
            ->where('created_at', '>', now()->subHours(2))->whereNotNull('worker_connection_id')
            ->whereNull('operator_failed_at')->pluck('worker_connection_id');

        return $pool->workers()->whereIn('id', $installing)->get()
            ->contains(fn ($worker): bool => ! app(WorkerPools::class)->ready($worker));
    }

    /**
     * Allocate an operator-reserved address without recycling an address from a previous run.
     * A failed workflow does not prove that the provider released the address.
     *
     * @param  WorkerPool  $pool  Locked destination pool.
     * @return string Private address with prefix.
     */
    private function automaticAddress(WorkerPool $pool): string
    {
        foreach ($pool->automatic_addresses ?? [] as $address) {
            if (! self::validAddress($address)) {
                continue;
            }
            $ip = explode('/', $address, 2)[0];
            if (! $this->registeredAddress($ip) && ! DB::table('infrastructure_runs')->where('operation', 'provision')
                ->where('private_address', 'like', $ip.'/%')->exists()) {
                return $address;
            }
        }

        throw ValidationException::withMessages(['automatic_addresses' => Copy::text('messages.worker-pools.automatic-addresses-exhausted')]);
    }

    /**
     * Check whether a registered worker owns the given private address.
     *
     * @param  string  $ip  IPv4 address without a prefix.
     * @return bool Whether the address is registered.
     */
    private function registeredAddress(string $ip): bool
    {
        return DB::table('worker_connections')->where(fn (Builder $query) => $query
            ->where('url', 'https://'.$ip)->orWhere('url', 'like', 'https://'.$ip.':%'))->exists();
    }
}
