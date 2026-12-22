<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerPool;

class ProviderSizeController extends Controller
{
    /**
     * Show provider machine sizes separately from environment allocations.
     *
     * @return View
     */
    public function edit(): View
    {
        abort_unless(app(Features::class)->enabled('aeris.wordpress-hosting'), 404);
        $this->requireSchema();
        $catalog = DB::table('provider_size_catalog')->where('id', 1)->first();
        abort_unless($catalog !== null, 503);

        return view('aeris::workers.provider-sizes', [
            'catalog' => $catalog,
            'hostingSizes' => EnvironmentSizes::options(),
            'sizes' => DB::table('provider_sizes')->orderBy('id')->get()->map(fn ($size): array => (array) $size)->all(),
        ]);
    }

    /**
     * Save the complete provider-size catalog and protect definitions in use.
     *
     * @param  Request  $request  Operator input.
     * @return RedirectResponse
     */
    public function update(Request $request): RedirectResponse
    {
        abort_unless(app(Features::class)->enabled('aeris.wordpress-hosting'), 404);
        $this->requireSchema();
        $data = $request->validate([
            'catalog_ready' => ['accepted'],
            'version' => ['required', 'integer', 'min:0'],
            'sizes' => ['sometimes', 'array', 'max:100'],
            'sizes.*' => ['required', 'array:id,provider,name,package_id,memory_gb,cpu_cores,storage_gb,usage,max_development_environments,max_staging_environments,max_production_environments'],
            'sizes.*.id' => ['nullable', 'integer', 'distinct', Rule::exists('provider_sizes', 'id')],
            'sizes.*.provider' => ['required', 'string', 'max:100'],
            'sizes.*.name' => ['required', 'string', 'max:100'],
            'sizes.*.package_id' => ['nullable', 'string', 'max:100'],
            'sizes.*.memory_gb' => ['required', 'integer', 'min:1', 'max:1000000'],
            'sizes.*.cpu_cores' => ['required', 'integer', 'min:1', 'max:1000000'],
            'sizes.*.storage_gb' => ['required', 'integer', 'min:1', 'max:1000000'],
            'sizes.*.usage' => ['required', Rule::in(WorkerPool::MODES)],
            'sizes.*.max_development_environments' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'sizes.*.max_staging_environments' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'sizes.*.max_production_environments' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ]);
        DB::transaction(function () use ($data): void {
            $catalog = DB::table('provider_size_catalog')->where('id', 1)->lockForUpdate()->first();
            abort_unless($catalog !== null, 503);
            if ((int) $catalog->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['sizes' => Copy::text('pages.provider-sizes.changed')]);
            }
            $rows = $data['sizes'] ?? [];
            $typeFields = ['max_development_environments', 'max_staging_environments', 'max_production_environments'];
            foreach ($rows as &$row) {
                foreach ($typeFields as $field) {
                    if (array_key_exists($field, $row)) {
                        $row[$field] = (int) ($row[$field] ?? 0);
                    }
                }
            }
            unset($row);
            $ids = collect($rows)->pluck('id')->filter()->map(fn ($id): int => (int) $id)->all();
            if (DB::table('provider_sizes')->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['sizes' => Copy::text('pages.provider-sizes.changed')]);
            }
            if (DB::table('portal_plans')->whereNotNull('provider_size_id')->whereNotIn('provider_size_id', $ids)->exists()
                || DB::table('worker_pools')->whereNotNull('provider_size_id')->whereNotIn('provider_size_id', $ids)->exists()
                || (Schema::hasTable('provisioning_profiles') && DB::table('provisioning_profiles')->whereNotIn('provider_size_id', $ids)->exists())) {
                throw ValidationException::withMessages(['sizes' => Copy::text('pages.provider-sizes.in-use')]);
            }
            $fixedFields = ['provider', 'name', 'package_id', 'memory_gb', 'cpu_cores', 'storage_gb', 'usage'];
            foreach ($rows as $row) {
                if (empty($row['id'])) {
                    continue;
                }
                $linked = DB::table('portal_plans')->where('provider_size_id', $row['id'])->exists()
                    || DB::table('worker_pools')->where('provider_size_id', $row['id'])->exists()
                    || (Schema::hasTable('provisioning_profiles') && DB::table('provisioning_profiles')->where('provider_size_id', $row['id'])->exists());
                if ($linked) {
                    $current = DB::table('provider_sizes')->where('id', $row['id'])->first();
                    foreach ($fixedFields as $field) {
                        if ((string) ($row[$field] ?? '') !== (string) ($current->$field ?? '')) {
                            throw ValidationException::withMessages(['sizes' => Copy::text('pages.provider-sizes.definition-fixed')]);
                        }
                    }
                }
            }
            DB::table('provider_sizes')->whereNotIn('id', $ids)->delete();
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                unset($row['id']);
                $row['updated_at'] = now();
                if ($id === null || $id === '') {
                    $row['created_at'] = now();
                    DB::table('provider_sizes')->insert($row);
                } else {
                    DB::table('provider_sizes')->where('id', $id)->update($row);
                }
            }
            DB::table('provider_size_catalog')->where('id', 1)->update(['version' => $catalog->version + 1]);
        });

        return redirect()->route('infrastructure.provider-sizes')->with('status', Copy::text('pages.provider-sizes.saved'));
    }

    /**
     * Explain the required migration before querying the catalog.
     *
     * @return void
     */
    private function requireSchema(): void
    {
        if (! Schema::hasTable('provider_size_catalog') || ! Schema::hasTable('provider_sizes')
            || ! Schema::hasColumn('portal_plans', 'provider_size_id')
            || ! Schema::hasColumn('worker_pools', 'provider_size_id')
            || ! Schema::hasColumn('provider_sizes', 'max_development_environments')
            || ! Schema::hasColumn('provider_sizes', 'max_staging_environments')
            || ! Schema::hasColumn('provider_sizes', 'max_production_environments')
            || Schema::hasColumn('provider_sizes', 'max_environments')) {
            abort(response(Copy::text('pages.provider-sizes.migration-required'), 503)
                ->header('Content-Type', 'text/plain; charset=UTF-8'));
        }
    }
}
