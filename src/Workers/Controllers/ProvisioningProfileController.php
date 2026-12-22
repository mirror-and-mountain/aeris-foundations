<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\ProviderSize;
use MM\Aeris\Workers\Services\ProvisioningRelease;
use MM\Aeris\Workers\Services\WorkerPools;

class ProvisioningProfileController extends Controller
{
    /**
     * Show non-secret preparation profiles and their machine sizes.
     *
     * @return View
     */
    public function edit(): View
    {
        $this->requireSchema();
        $catalog = DB::table('provisioning_profile_catalog')->where('id', 1)->first();
        abort_unless($catalog, 503);

        return view('aeris::workers.provisioning-profiles', [
            'catalog' => $catalog,
            'profiles' => DB::table('provisioning_profiles')->orderBy('id')->get(),
            'sizes' => DB::table('provider_sizes')->orderBy('provider')->orderBy('name')->get(),
            'connectors' => DB::table('provisioning_connectors')->join('locations', 'locations.id', '=', 'provisioning_connectors.location_id')
                ->select('provisioning_connectors.*', 'locations.name as location_name')->orderBy('provisioning_connectors.name')->get(),
        ]);
    }

    /**
     * Save the complete catalog after checking machine and host headroom.
     *
     * @param  Request  $request  Operator input.
     * @return RedirectResponse
     */
    public function update(Request $request): RedirectResponse
    {
        $this->requireSchema();
        $data = $request->validate([
            'catalog_ready' => ['accepted'],
            'version' => ['required', 'integer', 'min:0'],
            'profiles' => ['sometimes', 'array', 'max:100'],
            'profiles.*' => ['required', 'array:id,name,provider_size_id,system_disk_gb,api_port,site_cpu_millis,site_memory_mb,site_disk_mb,worker_version,runtime_version,runtime_reference,provisioning_connector_id'],
            'profiles.*.id' => ['nullable', 'integer', 'distinct', Rule::exists('provisioning_profiles', 'id')],
            'profiles.*.name' => ['required', 'string', 'max:100', 'distinct'],
            'profiles.*.provider_size_id' => ['required', 'integer', Rule::exists('provider_sizes', 'id')],
            'profiles.*.system_disk_gb' => ['required', 'integer', 'between:10,1000000'],
            'profiles.*.api_port' => ['required', 'integer', 'between:1024,65535'],
            'profiles.*.site_cpu_millis' => ['required', 'integer', 'between:1,1000000000'],
            'profiles.*.site_memory_mb' => ['required', 'integer', 'between:1,1000000000'],
            'profiles.*.site_disk_mb' => ['required', 'integer', 'between:1,1000000000'],
            'profiles.*.worker_version' => ['nullable', 'string', 'max:100'],
            'profiles.*.runtime_version' => ['nullable', 'string', 'max:100'],
            'profiles.*.runtime_reference' => ['nullable', 'string', 'max:160'],
            'profiles.*.provisioning_connector_id' => ['required', 'integer', Rule::exists('provisioning_connectors', 'id')],
        ]);
        DB::transaction(function () use ($data): void {
            $providerCatalog = DB::table('provider_size_catalog')->where('id', 1)->lockForUpdate()->first();
            $catalog = DB::table('provisioning_profile_catalog')->where('id', 1)->lockForUpdate()->first();
            abort_unless($providerCatalog && $catalog, 503);
            if ((int) $catalog->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['profiles' => Copy::text('pages.provisioning-profiles.changed')]);
            }
            $rows = $data['profiles'] ?? [];
            $ids = collect($rows)->pluck('id')->filter()->map(fn ($id): int => (int) $id)->all();
            if (DB::table('provisioning_profiles')->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['profiles' => Copy::text('pages.provisioning-profiles.changed')]);
            }
            foreach ($rows as $index => &$row) {
                $release = [];
                foreach (['worker_version', 'runtime_version', 'runtime_reference'] as $field) {
                    $release[$field] = ($row[$field] ?? '') === '' ? null : $row[$field];
                    $row[$field] = $release[$field];
                }
                if (count(array_filter($release, fn ($value) => $value !== null)) > 0 && ! ProvisioningRelease::valid($release)) {
                    throw ValidationException::withMessages(["profiles.$index" => Copy::text('pages.provisioning-profiles.release-invalid')]);
                }
                $row['provisioning_connector_id'] = (int) $row['provisioning_connector_id'];
                $size = DB::table('provider_sizes')->where('id', $row['provider_size_id'])->lockForUpdate()->first();
                $usable = $size ? ProviderSize::usableFor((int) $size->cpu_cores, (int) $size->memory_gb) : null;
                if (! $size || $row['system_disk_gb'] > $size->storage_gb
                    || $row['site_disk_mb'] >= $row['system_disk_gb'] * 1000
                    || $row['site_cpu_millis'] > $usable['cpu_millis']
                    || $row['site_memory_mb'] > $usable['memory_mb']) {
                    throw ValidationException::withMessages(["profiles.$index" => Copy::text('pages.provisioning-profiles.capacity-invalid')]);
                }
            }
            unset($row);
            DB::table('provisioning_profiles')->whereNotIn('id', $ids)->delete();
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                unset($row['id']);
                $row['updated_at'] = now();
                if ($id === null || $id === '') {
                    $row['created_at'] = now();
                    DB::table('provisioning_profiles')->insert($row);
                } else {
                    DB::table('provisioning_profiles')->where('id', $id)->update($row);
                }
            }
            DB::table('provisioning_profile_catalog')->where('id', 1)->update(['version' => $catalog->version + 1]);
        });

        return to_route('infrastructure.profiles')->with('status', Copy::text('pages.provisioning-profiles.saved'));
    }

    /**
     * Require enabled pools and an installed profile schema.
     *
     * @return void
     */
    private function requireSchema(): void
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        if (! Schema::hasTable('provisioning_profile_catalog') || ! Schema::hasTable('provisioning_profiles')
            || ! Schema::hasColumn('provisioning_profiles', 'worker_version')
            || ! Schema::hasColumn('provisioning_profiles', 'runtime_version')
            || ! Schema::hasColumn('provisioning_profiles', 'runtime_reference')
            || ! Schema::hasColumn('provisioning_profiles', 'provisioning_connector_id')) {
            abort(response(Copy::text('pages.provisioning-profiles.migration-required'), 503)->header('Content-Type', 'text/plain; charset=UTF-8'));
        }
    }
}
