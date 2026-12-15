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
     * Show the management overview of organizations, sites and workers.
     *
     * @return View
     */
    public function show(): View
    {
        $settings = PortalSetting::current();
        $showSetup = $settings->setup_completed_at === null && ! WorkerConnection::query()->exists();

        return view('aeris::dashboard.index', [
            'organizationCount' => Models::organization()::count(),
            'organizationSiteCount' => Site::count(),
            'showSetup' => $showSetup,
            'workerCount' => WorkerConnection::count(),
        ]);
    }
}
