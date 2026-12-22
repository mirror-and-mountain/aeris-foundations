<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Models\ProviderSize;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\InfrastructureProvisioning;
use MM\Aeris\Workers\Services\ProvisioningRelease;
use MM\Aeris\Workers\Services\WorkerBundleArchive;
use MM\Aeris\Workers\Services\WorkerPools;
use MM\Aeris\Workers\Services\WorkerUsage;

class WorkerPoolController extends Controller
{
    /**
     * List pool policies using only saved observations.
     *
     * @return View
     */
    public function index(): View
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $pools = WorkerPool::with(['location', 'providerSize'])->orderBy('name')->get();

        return view('aeris::workers.pools.index', ['pools' => $pools,
            'sizes' => ProviderSize::orderBy('provider')->orderBy('name')->get(),
            'locations' => Location::orderBy('name')->get(),
            'plans' => $pools->mapWithKeys(fn (WorkerPool $pool): array => [$pool->id => $pool->plans()->count()]),
            'reports' => $pools->mapWithKeys(fn (WorkerPool $pool): array => [$pool->id => app(WorkerPools::class)->report($pool)])]);
    }

    /**
     * Show a new pool policy, optionally prefilled from the pools matrix.
     *
     * @param  Request  $request  Optional machine size and location query.
     * @return View
     */
    public function create(Request $request): View
    {
        return $this->form(new WorkerPool(['enabled' => true,
            'provider_size_id' => $request->integer('provider_size_id') ?: null,
            'location_id' => $request->integer('location_id') ?: null,
            'minimum_spare_workers' => 1, 'maximum_workers' => 10,
            'spare_cpu_millis' => 0, 'spare_memory_mb' => 0, 'spare_disk_mb' => 0]));
    }

    /**
     * Show a pool's editable thresholds without allowing its isolation mode to change.
     *
     * @param  WorkerPool  $pool  Pool policy.
     * @return View
     */
    public function edit(WorkerPool $pool): View
    {
        return $this->form($pool);
    }

    /**
     * Create a pool and assign only idle workers.
     *
     * @param  Request  $request  Policy form.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        DB::transaction(function () use ($data): void {
            $catalog = DB::table('provider_size_catalog')->where('id', 1)->lockForUpdate()->first();
            abort_unless($catalog !== null, 503);
            $size = DB::table('provider_sizes')->where('id', $data['provider_size_id'])->lockForUpdate()->first();
            abort_unless($size !== null, 422);
            $pool = WorkerPool::create(Arr::except($data, 'workers') + ['mode' => $size->usage]);
            $this->assign($pool, $data['workers'] ?? []);
        });

        return redirect()->route('infrastructure.pools.index')->with('status', Copy::text('messages.worker-pools.saved'));
    }

    /**
     * Update thresholds and safely move idle worker memberships.
     *
     * @param  Request  $request  Policy form.
     * @param  WorkerPool  $pool  Existing pool.
     * @return RedirectResponse
     */
    public function update(Request $request, WorkerPool $pool): RedirectResponse
    {
        $data = $this->validated($request, $pool);
        DB::transaction(function () use ($data, $pool): void {
            $current = WorkerPool::lockForUpdate()->findOrFail($pool->id);
            $current->fill(Arr::except($data, 'workers'))->saveOrFail();
            $this->assign($current, $data['workers'] ?? []);
        });

        return redirect()->route('infrastructure.pools.index')->with('status', Copy::text('messages.worker-pools.saved'));
    }

    /**
     * Delete an unused pool and its finished run history after explicit inspection.
     *
     * @param  Request  $request  Pool-name confirmation and external-resource acknowledgment.
     * @param  WorkerPool  $pool  Pool to remove.
     * @param  WorkerBundleArchive  $archives  Private provisioning bundle storage.
     * @return RedirectResponse
     */
    public function destroy(Request $request, WorkerPool $pool, WorkerBundleArchive $archives): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $data = $request->validate([
            'confirmation' => ['required', 'string'],
            'inspected' => ['accepted'],
        ]);
        $archivesToDelete = DB::transaction(function () use ($pool, $data): array {
            $current = WorkerPool::lockForUpdate()->findOrFail($pool->id);
            if ($current->name !== $data['confirmation']) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.worker-pools.delete-confirmation')]);
            }
            if ($current->workers()->exists()
                || DB::table('portal_site_requests')->where('plan_snapshot->worker_pool->id', $current->id)->exists()) {
                throw ValidationException::withMessages(['pool' => Copy::text('messages.worker-pools.delete-in-use')]);
            }
            $runs = DB::table('infrastructure_runs')->where('worker_pool_id', $current->id)->lockForUpdate()->get();
            foreach ($runs as $run) {
                if (! in_array($run->status, ['success', 'failure', 'cancelled', 'timed_out', 'startup_failure', 'skipped', 'stale'], true)
                    || in_array($run->bundle_state, ['queued', 'building'], true)) {
                    throw ValidationException::withMessages(['pool' => Copy::text('messages.worker-pools.delete-active-runs')]);
                }
            }
            $ids = $runs->pluck('id')->all();
            DB::table('infrastructure_run_events')->whereIn('infrastructure_run_id', $ids)->delete();
            DB::table('infrastructure_runs')->whereIn('id', $ids)->delete();
            $current->deleteOrFail();

            return $runs->where('bundle_state', 'ready')->pluck('id')->all();
        });
        foreach ($archivesToDelete as $id) {
            $archives->delete($id);
        }

        return redirect()->route('infrastructure.pools.index')->with('status', Copy::text('messages.worker-pools.deleted'));
    }

    /**
     * Prepare existing component-based pool forms.
     *
     * @param  WorkerPool  $pool  Existing or new policy.
     * @return View
     */
    private function form(WorkerPool $pool): View
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $this->requireProviderSizeSchema();

        return view('aeris::workers.pools.form', ['pool' => $pool,
            'providerSizes' => ProviderSize::orderBy('provider')->orderBy('name')->get(),
            'locations' => Location::orderBy('name')->get(),
            'taken' => WorkerPool::whereKeyNot($pool->id)->get(['provider_size_id', 'location_id'])
                ->map(fn (WorkerPool $other): string => $other->provider_size_id.':'.$other->location_id)->values(),
            'automaticProfiles' => DB::table('provisioning_profiles')
                ->join('provisioning_connectors', 'provisioning_connectors.id', '=', 'provisioning_profiles.provisioning_connector_id')
                ->select('provisioning_profiles.*', 'provisioning_connectors.location_id')->orderBy('provisioning_profiles.name')->get()
                ->filter(fn ($profile): bool => $this->profileHasRelease($profile))
                ->map(fn ($profile): array => ['id' => $profile->id, 'name' => $profile->name,
                    'provider_size_id' => (int) $profile->provider_size_id, 'location_id' => (int) $profile->location_id])->values(),
            'workers' => WorkerConnection::whereNull('worker_pool_id')
                ->when($pool->exists, fn ($query) => $query->orWhere('worker_pool_id', $pool->id))->orderBy('name')->get(),
            'selectedWorkers' => $pool->exists ? $pool->workers()->pluck('id')->all() : []]);
    }

    /**
     * Validate explicit isolation, capacity targets and inventory limits.
     *
     * @param  Request  $request  Operator input.
     * @param  WorkerPool|null  $pool  Existing pool whose size, location and isolation mode are immutable.
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?WorkerPool $pool = null): array
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $this->requireProviderSizeSchema();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('worker_pools')->ignore($pool?->id)],
            'provider_size_id' => $pool === null ? ['required', 'integer', Rule::exists('provider_sizes', 'id')] : ['prohibited'],
            'location_id' => $pool === null ? ['required', 'integer', Rule::exists('locations', 'id'),
                Rule::unique('worker_pools')->where('provider_size_id', $request->integer('provider_size_id'))] : ['prohibited'],
            'enabled' => ['required', 'boolean'],
            'minimum_spare_workers' => ['required', 'integer', 'min:0', 'max:1000'],
            'maximum_workers' => ['required', 'integer', 'min:1', 'max:1000', 'gte:minimum_spare_workers'],
            'spare_cpu_millis' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'spare_memory_mb' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'spare_disk_mb' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'workers' => ['sometimes', 'array', 'max:1000'],
            'workers.*' => ['required', 'integer', 'distinct', Rule::exists('worker_connections', 'id')],
            'automatic_profile_id' => ['nullable', 'integer'],
            'automatic_addresses' => ['nullable', 'string', 'max:19000'],
        ], ['location_id.unique' => Copy::text('messages.worker-pools.location-taken')]);
        $sizeId = $pool?->provider_size_id ?? (int) $data['provider_size_id'];
        $data = array_key_exists('automatic_profile_id', $data) || array_key_exists('automatic_addresses', $data)
            ? $this->automaticSettings($sizeId, $pool?->location_id ?? (int) $data['location_id'], $data)
            : Arr::except($data, ['automatic_profile_id', 'automatic_addresses']);
        $mode = $pool?->mode ?? ProviderSize::findOrFail($sizeId)->usage;
        if ($mode !== 'shared'
            && ($data['spare_cpu_millis'] > 0 || $data['spare_memory_mb'] > 0 || $data['spare_disk_mb'] > 0)) {
            throw ValidationException::withMessages(['spare_cpu_millis' => Copy::text('messages.worker-pools.shared-headroom')]);
        }
        if (count($data['workers'] ?? []) > $data['maximum_workers']) {
            throw ValidationException::withMessages(['workers' => Copy::text('messages.worker-pools.maximum')]);
        }

        return $data;
    }

    /**
     * Verify the selected profile and normalize the operator's address inventory.
     *
     * @param  int  $sizeId  Pool machine size.
     * @param  int  $locationId  Pool location.
     * @param  array<string, mixed>  $data  Validated operator input.
     * @return array<string, mixed> Pool settings ready for persistence.
     */
    private function automaticSettings(int $sizeId, int $locationId, array $data): array
    {
        $profileId = $data['automatic_profile_id'] ?? null;
        $addresses = InfrastructureProvisioning::expandAddresses($data['automatic_addresses'] ?? '');
        if ($profileId !== null) {
            $profile = (new WorkerPool)->profiles($sizeId, $locationId)->where('provisioning_profiles.id', $profileId)->first();
            if ($profile === null || ! $this->profileHasRelease($profile)) {
                throw ValidationException::withMessages(['automatic_profile_id' => Copy::text('pages.infrastructure-runs.release-required')]);
            }
        }
        if ($profileId !== null && $addresses === []) {
            throw ValidationException::withMessages(['automatic_addresses' => Copy::text('messages.worker-pools.automatic-addresses-invalid')]);
        }

        return array_replace($data, ['automatic_profile_id' => $profileId, 'automatic_addresses' => $addresses]);
    }

    /**
     * Check the release fields of a saved provisioning profile.
     *
     * @param  \stdClass  $profile  Profile record.
     * @return bool Whether both releases are pinned.
     */
    private function profileHasRelease(\stdClass $profile): bool
    {
        return ProvisioningRelease::valid(Arr::only((array) $profile, ['worker_version', 'runtime_version', 'runtime_reference']));
    }

    /**
     * Explain required migrations before displaying or saving provider-size bindings.
     *
     * @return void
     */
    private function requireProviderSizeSchema(): void
    {
        if (! Schema::hasTable('provider_size_catalog') || ! Schema::hasTable('provider_sizes')
            || ! Schema::hasColumn('worker_pools', 'provider_size_id')) {
            abort(response(Copy::text('pages.provider-sizes.migration-required'), 503)
                ->header('Content-Type', 'text/plain; charset=UTF-8'));
        }
    }

    /**
     * Serialize membership changes with site placement and checkout claims.
     *
     * @param  WorkerPool  $pool  Locked or newly created pool.
     * @param  array<int, int|string>  $ids  Desired pool members.
     * @return void
     */
    private function assign(WorkerPool $pool, array $ids): void
    {
        $ids = array_map('intval', $ids);
        $workers = WorkerConnection::where('worker_pool_id', $pool->id)->orWhereIn('id', $ids)
            ->orderBy('id')->lockForUpdate()->get();
        if (array_diff($ids, $workers->modelKeys()) !== []) {
            throw ValidationException::withMessages(['workers' => Copy::text('messages.worker-pools.workers-unavailable')]);
        }
        foreach ($workers as $worker) {
            $target = in_array($worker->id, $ids, true) ? $pool->id : null;
            if ($worker->worker_pool_id === $target) {
                continue;
            }
            if ($worker->worker_pool_id !== null && $worker->worker_pool_id !== $pool->id) {
                throw ValidationException::withMessages(['workers' => Copy::text('messages.worker-pools.other-pool')]);
            }
            $usage = app(WorkerUsage::class);
            if ($usage->hasSites($worker->id) || $usage->hasPendingWork($worker)) {
                throw ValidationException::withMessages(['workers' => Copy::text('messages.worker-pools.busy')]);
            }
            $worker->forceFill(['worker_pool_id' => $target])->saveOrFail();
        }
    }
}
