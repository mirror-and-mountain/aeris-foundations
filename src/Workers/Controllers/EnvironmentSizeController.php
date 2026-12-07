<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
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
        return view('aeris::workers.sizes', [
            'sizes' => EnvironmentSizes::current(),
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
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->environment_sizes = $sizes;
        $settings->saveOrFail();

        return redirect()->route('infrastructure.sizes')->with('status', Copy::text('pages.infrastructure.saved'));
    }
}
