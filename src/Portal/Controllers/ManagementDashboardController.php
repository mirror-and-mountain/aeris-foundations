<?php

namespace MM\Aeris\Portal\Controllers;

use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Models\WorkerConnection;

class ManagementDashboardController extends Controller
{
    /**
     * Show management overview when organizations are enabled, otherwise local sites.
     *
     * @return View
     */
    public function show(): View
    {
        $settings = PortalSetting::current();
        $showSetup = $settings->setup_completed_at === null && ! WorkerConnection::query()->exists();
        if (! $settings->organizationsEnabled()) {
            return view('aeris::sites.index', ['showSetup' => $showSetup, 'workerCount' => WorkerConnection::count()]);
        }

        return view('aeris::dashboard.index', [
            'organizationCount' => Models::organization()::count(),
            'organizationSiteCount' => Site::whereNotNull('organization_id')->count(),
            'showSetup' => $showSetup,
            'workerCount' => WorkerConnection::count(),
        ]);
    }
}
