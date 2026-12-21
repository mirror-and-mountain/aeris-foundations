<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureActions;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\ProvisioningRelease;
use MM\Aeris\Workers\Services\WorkerPools;
use Symfony\Component\HttpFoundation\IpUtils;

class InfrastructureRunController extends Controller
{
    /**
     * Show the configured target and recent preparation runs for one pool.
     *
     * @param  WorkerPool  $pool  Selected policy.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @return View
     */
    public function index(WorkerPool $pool, InfrastructureActions $github): View
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $runs = DB::table('infrastructure_runs')->where('worker_pool_id', $pool->id)->latest()->limit(25)->get();
        $events = Schema::hasTable('infrastructure_run_events')
            ? DB::table('infrastructure_run_events')->whereIn('infrastructure_run_id', $runs->pluck('id'))
                ->orderBy('created_at')->get()->groupBy('infrastructure_run_id')
            : collect();

        return view('aeris::workers.pools.runs', [
            'pool' => $pool,
            'profiles' => Schema::hasTable('provisioning_profiles') && $pool->provider_size_id !== null
                ? DB::table('provisioning_profiles')->where('provider_size_id', $pool->provider_size_id)->orderBy('name')->get()
                : collect(),
            'connectors' => Schema::hasTable('provisioning_connectors')
                ? DB::table('provisioning_connectors')->get()->keyBy('id') : collect(),
            'defaultTarget' => $github->defaultTarget(),
            'runs' => $runs, 'events' => $events,
            'operatorFailureAvailable' => Schema::hasColumn('infrastructure_runs', 'operator_failed_at'),
            'workers' => Schema::hasColumn('infrastructure_runs', 'worker_connection_id')
                ? WorkerConnection::whereIn('id', $runs->pluck('worker_connection_id')->filter())->get()->keyBy('id') : collect(),
        ]);
    }

    /**
     * Journal each attempt before dispatch so an ambiguous result remains visible.
     *
     * @param  Request  $request  Operator preparation inputs.
     * @param  WorkerPool  $pool  Selected policy.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @return RedirectResponse
     */
    public function store(Request $request, WorkerPool $pool, InfrastructureActions $github): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled() && $pool->enabled, 404);
        $data = $request->validate([
            'profile_id' => ['required', 'integer', 'min:1'],
            'operation' => ['required', 'string', 'in:preview,preflight,provision'],
            'private_address' => ['required', 'string', 'max:18', function ($attribute, $value, $fail): void {
                [$ip, $prefix] = array_pad(explode('/', $value, 2), 2, '');
                if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    || ! preg_match('/^([89]|[12][0-9]|30)$/D', $prefix)
                    || ! IpUtils::checkIp($ip, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'])) {
                    $fail(Copy::text('messages.infrastructure-runs.address'));

                    return;
                }
                $mask = (1 << (32 - (int) $prefix)) - 1;
                $host = ip2long($ip) & $mask;
                if ($host === 0 || $host === $mask || (int) $prefix < (str_starts_with($ip, '10.') ? 8 : (str_starts_with($ip, '172.') ? 12 : 16))) {
                    $fail(Copy::text('messages.infrastructure-runs.address'));
                }
            }],
        ]);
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
        $provision = $data['operation'] === 'provision';
        $data['preflight'] = $data['operation'] !== 'preview';
        if ($provision) {
            $this->assertProvisioningAvailable();
        }
        $id = (string) Str::uuid();
        $connector = null;
        $connectorId = DB::table('provisioning_profiles')->where('id', $data['profile_id'])->value('provisioning_connector_id');
        if ($connectorId !== null) {
            $connector = DB::table('provisioning_connectors')->where('id', $connectorId)->first();
            if (! $connector) {
                throw ValidationException::withMessages(['profile_id' => Copy::text('pages.provisioning-profiles.connector-changed')]);
            }
        }
        $target = $github->target($connector);
        $inputs = DB::transaction(function () use ($data, $id, $pool, $target, $connector, $provision): array {
            $providerCatalog = DB::table('provider_size_catalog')->where('id', 1)->lockForUpdate()->first();
            $profileCatalog = DB::table('provisioning_profile_catalog')->where('id', 1)->lockForUpdate()->first();
            abort_unless($providerCatalog && $profileCatalog, 503);
            $current = WorkerPool::lockForUpdate()->findOrFail($pool->id);
            abort_unless($current->enabled, 404);
            $inputs = [
                'environment' => $target['environment'], 'pool_id' => (string) $current->id,
                'request_id' => $id, 'profile' => '', 'pool_mode' => $current->mode,
                'private_address' => $data['private_address'], 'preflight' => $data['preflight'] ? 'true' : 'false',
                'operation' => $provision ? 'provision' : 'preview',
            ];
            $profile = DB::table('provisioning_profiles')->where('id', $data['profile_id'])->lockForUpdate()->first();
            $size = $current->providerSize;
            if ($profile && ($profile->provisioning_connector_id === null ? null : (int) $profile->provisioning_connector_id) !== $connector?->id) {
                throw ValidationException::withMessages(['profile_id' => Copy::text('pages.provisioning-profiles.connector-changed')]);
            }
            if (! $profile || ! $size || (int) $profile->provider_size_id !== $size->id
                || $size->usage !== $current->mode || ! filled($size->package_id)) {
                throw ValidationException::withMessages(['profile_id' => Copy::text('pages.provisioning-profiles.profile-unavailable')]);
            }
            $inputs['profile'] = 'portal-'.$profile->id;
            $release = ['worker_version' => $profile->worker_version, 'runtime_version' => $profile->runtime_version,
                'runtime_reference' => $profile->runtime_reference];
            if (count(array_filter($release, fn ($value) => $value !== null)) === 0) {
                $release = null;
            } elseif (! ProvisioningRelease::valid($release)) {
                throw ValidationException::withMessages(['profile_id' => Copy::text('pages.provisioning-profiles.release-invalid')]);
            }
            $profileSnapshot = ['schema_version' => 1, 'pool_mode' => $current->mode,
                'system_disk_gb' => (int) $profile->system_disk_gb,
                'worker' => ['api_port' => (int) $profile->api_port, 'site_cpu_millis' => (int) $profile->site_cpu_millis,
                    'site_memory_mb' => (int) $profile->site_memory_mb, 'site_disk_mb' => (int) $profile->site_disk_mb]];
            if ($release !== null) {
                $profileSnapshot['releases'] = $release;
            }
            $inputs['profile_json'] = json_encode($profileSnapshot, JSON_THROW_ON_ERROR);
            $inputs['package_id'] = $size->package_id;
            if ($provision) {
                $this->assertProvisionable($current, $release, $data['private_address']);
            }
            $hostingPolicy = $size->hostingSizePolicy();
            foreach ($hostingPolicy as &$sizes) {
                $sizes = (object) $sizes;
            }
            unset($sizes);
            $installationPolicy = [
                'schema_version' => 1,
                'site_disk_mb' => (int) $profile->site_disk_mb,
                'resources' => [
                    'cpu_millis' => (int) $profile->site_cpu_millis,
                    'memory_mb' => (int) $profile->site_memory_mb,
                    'max_environments' => $size->max_environments,
                    'environment_type_limits' => [
                        'development' => $size->max_development_environments,
                        'staging' => $size->max_staging_environments,
                        'production' => $size->max_production_environments,
                    ],
                    'hosting_size_policy' => (object) $hostingPolicy,
                ],
            ];
            $snapshot = ['profile_payload' => $inputs['profile_json'], 'profile_name' => $profile->name,
                'provider_package_id' => $inputs['package_id'],
                'installation_policy' => json_encode($installationPolicy, JSON_THROW_ON_ERROR),
                'release_snapshot' => $release === null ? null : json_encode($release, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
            DB::table('infrastructure_runs')->insert($target + $snapshot + [
                'id' => $id, 'worker_pool_id' => $current->id, 'provisioning_connector_id' => $connector?->id,
                'status' => 'unconfirmed', 'profile' => $inputs['profile'], 'operation' => $inputs['operation'],
                'preflight' => $data['preflight'], 'private_address' => $data['private_address'],
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $inputs;
        });
        $run = $github->dispatch($inputs, $target);
        DB::table('infrastructure_runs')->where('id', $id)->update(['run_id' => $run, 'status' => 'queued', 'updated_at' => now()]);
        $this->recordCommit($id, $run, $target, $github);

        return to_route('infrastructure.runs.index', $pool)->with('status', Copy::text('messages.infrastructure-runs.sent'));
    }

    /**
     * Require the durable worker-bundle queue a provisioned server downloads its installer from.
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
     * Refuse a billable server the pool cannot accept: it needs a pinned release, room under the
     * pool maximum (counting servers still being provisioned) and an unused private address.
     *
     * @param  WorkerPool  $pool  Locked destination pool.
     * @param  array<string, string>|null  $release  Profile release selection.
     * @param  string  $address  Requested private address with prefix.
     * @return void
     */
    private function assertProvisionable(WorkerPool $pool, ?array $release, string $address): void
    {
        if ($release === null) {
            throw ValidationException::withMessages(['profile_id' => Copy::text('pages.infrastructure-runs.release-required')]);
        }
        $pending = $this->pendingProvisionRuns()->where('worker_pool_id', $pool->id)->count();
        if ($pool->workers()->count() + $pending >= $pool->maximum_workers) {
            throw ValidationException::withMessages(['operation' => Copy::text('pages.infrastructure-runs.pool-full')]);
        }
        $ip = explode('/', $address, 2)[0];
        if (DB::table('worker_connections')->where('url', 'like', 'https://'.$ip.':%')->exists()
            || $this->pendingProvisionRuns()->where('private_address', 'like', $ip.'/%')->exists()) {
            throw ValidationException::withMessages(['private_address' => Copy::text('pages.infrastructure-runs.address-in-use')]);
        }
    }

    /**
     * Select provision runs that may still create a server and have not yet produced a worker.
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
     * Record the commit GitHub resolved the requested branch or tag to; a failed lookup is retried on refresh or callback.
     *
     * @param  string  $id  Local request UUID.
     * @param  int  $run  GitHub workflow run ID.
     * @param  array<string, string>  $target  Resolved dispatch target.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @return void
     */
    private function recordCommit(string $id, int $run, array $target, InfrastructureActions $github): void
    {
        try {
            $commit = $github->run($run, $target)['commit'];
        } catch (ValidationException) {
            return;
        }
        if ($commit !== null) {
            DB::table('infrastructure_runs')->where('id', $id)->whereNull('commit_sha')->update(['commit_sha' => $commit]);
        }
    }

    /**
     * Refresh GitHub status from the recorded repository and installation without changing pool membership or readiness.
     *
     * @param  WorkerPool  $pool  Owning pool.
     * @param  string  $run  Local request UUID.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @return RedirectResponse
     */
    public function refresh(WorkerPool $pool, string $run, InfrastructureActions $github): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $record = DB::table('infrastructure_runs')->where('worker_pool_id', $pool->id)->where('id', $run)->first();
        abort_unless($record && $record->run_id, 404);
        $remote = $github->run((int) $record->run_id, $github->target($record));
        DB::table('infrastructure_runs')->where('id', $run)->update(['status' => $remote['status'], 'updated_at' => now()]
            + ($remote['commit'] !== null && Schema::hasColumn('infrastructure_runs', 'commit_sha')
                && ($record->commit_sha ?? null) === null ? ['commit_sha' => $remote['commit']] : []));

        return to_route('infrastructure.runs.index', $pool);
    }

    /**
     * Record an inspected provisioning failure without changing the GitHub result or external resources.
     *
     * @param  Request  $request  Operator confirmation and reason.
     * @param  WorkerPool  $pool  Owning pool.
     * @param  string  $run  Local request UUID.
     * @return RedirectResponse
     */
    public function markFailed(Request $request, WorkerPool $pool, string $run): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        abort_unless(Schema::hasColumn('infrastructure_runs', 'operator_failed_at'), 503);
        $data = $request->validate([
            'confirmation' => ['required', 'string', 'in:'.$run],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($request, $pool, $run, $data): void {
            $record = DB::table('infrastructure_runs')->where('worker_pool_id', $pool->id)
                ->where('id', $run)->lockForUpdate()->first();
            abort_unless($record, 404);
            if ($record->operation !== 'provision' || $record->status !== 'success' || $record->operator_failed_at !== null) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.infrastructure-runs.failure-unavailable')]);
            }
            DB::table('infrastructure_runs')->where('id', $run)->update([
                'operator_failed_at' => now(),
                'operator_failure_reason' => $data['reason'],
                'operator_failure_by' => (string) $request->user('web')->getAuthIdentifier(),
                'updated_at' => now(),
            ]);
        });

        return to_route('infrastructure.runs.index', $pool)->with('status', Copy::text('messages.infrastructure-runs.failure-recorded'));
    }
}
