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
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\WorkerBundleArchive;
use MM\Aeris\Workers\Services\WorkerPools;
use MM\Aeris\Workers\Services\WorkerUsage;

class WorkerPoolController extends Controller
{
    /**
     * Offer the infrastructure-policy opt-in without changing manual provisioning.
     *
     * @return View
     */
    public function settings(): View
    {
        abort_unless(app(Features::class)->enabled('aeris.wordpress-hosting'), 404);

        return view('aeris::workers.pools.settings', ['settings' => PortalSetting::current()]);
    }

    /**
     * Enable or disable new pool placements while preserving existing isolation.
     *
     * @param  Request  $request  Authorized operator.
     * @return RedirectResponse
     */
    public function updateSettings(Request $request): RedirectResponse
    {
        abort_unless(app(Features::class)->enabled('aeris.wordpress-hosting'), 404);
        $data = $request->validate(['worker_pools_enabled' => ['required', 'boolean']]);
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->worker_pools_enabled = $data['worker_pools_enabled'];
        $settings->saveOrFail();

        return redirect()->route('infrastructure.settings')->with('status', Copy::text('messages.worker-pools.settings-saved'));
    }

    /**
     * List pool policies using only saved observations.
     *
     * @return View
     */
    public function index(): View
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $pools = WorkerPool::withCount('plans')->orderBy('name')->get();

        return view('aeris::workers.pools.index', ['pools' => $pools,
            'reports' => $pools->mapWithKeys(fn (WorkerPool $pool): array => [$pool->id => app(WorkerPools::class)->report($pool)])]);
    }

    /**
     * Show a new pool policy and manually registered workers.
     *
     * @return View
     */
    public function create(): View
    {
        return $this->form(new WorkerPool(['mode' => 'shared', 'enabled' => true,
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
            if (($data['provider_size_id'] ?? null) !== null) {
                $catalog = DB::table('provider_size_catalog')->where('id', 1)->lockForUpdate()->first();
                abort_unless($catalog !== null, 503);
                $size = DB::table('provider_sizes')->where('id', $data['provider_size_id'])->lockForUpdate()->first();
                if ($size === null || $size->usage !== $data['mode']) {
                    throw ValidationException::withMessages(['provider_size_id' => Copy::text('pages.provider-sizes.pool-mode')]);
                }
            }
            $pool = WorkerPool::create(Arr::except($data, 'workers'));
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
            if ($current->workers()->exists() || $current->plans()->exists()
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
            'providerSizes' => DB::table('provider_sizes')->orderBy('provider')->orderBy('name')->get(),
            'workers' => WorkerConnection::whereNull('worker_pool_id')
                ->when($pool->exists, fn ($query) => $query->orWhere('worker_pool_id', $pool->id))->orderBy('name')->get(),
            'selectedWorkers' => $pool->exists ? $pool->workers()->pluck('id')->all() : []]);
    }

    /**
     * Validate explicit isolation, capacity targets and inventory limits.
     *
     * @param  Request  $request  Operator input.
     * @param  WorkerPool|null  $pool  Existing pool whose isolation mode is immutable.
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?WorkerPool $pool = null): array
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $this->requireProviderSizeSchema();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('worker_pools')->ignore($pool?->id)],
            'mode' => $pool === null ? ['required', Rule::in(WorkerPool::MODES)] : ['prohibited'],
            'provider_size_id' => $pool === null ? ['nullable', 'integer', Rule::exists('provider_sizes', 'id')] : ['prohibited'],
            'enabled' => ['required', 'boolean'],
            'minimum_spare_workers' => ['required', 'integer', 'min:0', 'max:1000'],
            'maximum_workers' => ['required', 'integer', 'min:1', 'max:1000', 'gte:minimum_spare_workers'],
            'spare_cpu_millis' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'spare_memory_mb' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'spare_disk_mb' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'workers' => ['sometimes', 'array', 'max:1000'],
            'workers.*' => ['required', 'integer', 'distinct', Rule::exists('worker_connections', 'id')],
        ]);
        if (($pool?->mode ?? $data['mode']) !== 'shared'
            && ($data['spare_cpu_millis'] > 0 || $data['spare_memory_mb'] > 0 || $data['spare_disk_mb'] > 0)) {
            throw ValidationException::withMessages(['spare_cpu_millis' => Copy::text('messages.worker-pools.shared-headroom')]);
        }
        if (count($data['workers'] ?? []) > $data['maximum_workers']) {
            throw ValidationException::withMessages(['workers' => Copy::text('messages.worker-pools.maximum')]);
        }

        return $data;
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
