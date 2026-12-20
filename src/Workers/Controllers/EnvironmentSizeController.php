<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\ProviderSize;
use MM\Aeris\Workers\Models\WorkerConnection;

class EnvironmentSizeController extends Controller
{
    /**
     * Show the portal's environment size catalog.
     *
     * @return View
     */
    public function edit(): View
    {
        $sizes = EnvironmentSizes::current();
        $defaults = [];
        foreach (ResourcePlans::ENVIRONMENTS as $environment) {
            $defaults[$environment] = ResourceAllocations::defaults($environment);
            foreach ($sizes[$environment] as &$size) {
                $size['custom_allocation'] = array_key_exists('allocation', $size);
                $size['allocation'] = EnvironmentSizes::allocation($size, $environment);
            }
            unset($size);
        }

        return view('aeris::workers.sizes', [
            'sizes' => $sizes, 'allocationDefaults' => $defaults,
            'workers' => WorkerConnection::orderBy('name')->get(),
        ]);
    }

    /**
     * Save the portal's environment size catalog.
     *
     * @param  Request  $request  Submitted sizes.
     * @return RedirectResponse
     */
    public function update(Request $request): RedirectResponse
    {
        $sizes = EnvironmentSizes::validate($request->input('sizes'));
        DB::transaction(function () use ($sizes): void {
            if (Schema::hasColumn('provider_sizes', 'hosting_size_limits')) {
                abort_unless(Schema::hasTable('provider_size_catalog')
                    && DB::table('provider_size_catalog')->where('id', 1)->lockForUpdate()->first(), 503);
                foreach (ProviderSize::whereNotNull('hosting_size_limits')->get() as $providerSize) {
                    foreach ($providerSize->hosting_size_limits as $environment => $limits) {
                        $ids = array_column($sizes[$environment] ?? [], 'id');
                        foreach (array_keys($limits) as $id) {
                            if (! in_array((string) $id, $ids, true)) {
                                throw ValidationException::withMessages(['sizes' => Copy::text('pages.provider-sizes.hosting-size-in-use')]);
                            }
                        }
                    }
                }
            }
            $settings = PortalSetting::current();
            $settings->id = 1;
            $settings->environment_sizes = $sizes;
            $settings->saveOrFail();
        });

        return redirect()->route('infrastructure.sizes')->with('status', Copy::text('pages.infrastructure.saved'));
    }
}
