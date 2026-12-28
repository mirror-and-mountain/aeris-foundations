<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;

class EnvironmentSizeController extends Controller
{
    /**
     * Show machine and worker budget recommendations for a hosting plan.
     *
     * @return View
     */
    public function calculator(): View
    {
        return view('aeris::workers.capacity-calculator', ['sizes' => EnvironmentSizes::options()]);
    }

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
            $settings = PortalSetting::current();
            $settings->id = 1;
            $settings->environment_sizes = $sizes;
            $settings->saveOrFail();
        });

        return redirect()->route('infrastructure.sizes')->with('status', Copy::text('pages.infrastructure.saved'));
    }
}
