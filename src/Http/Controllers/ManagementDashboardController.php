<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\View\View;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\Site;
use MM\Aeris\Support\Models;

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
        if (! $settings->organizationsEnabled()) {
            return view('aeris::sites.index');
        }

        return view('aeris::management.dashboard', [
            'organizationCount' => Models::organization()::count(),
            'organizationSiteCount' => Site::whereNotNull('organization_id')->count(),
            'userCount' => $settings->usersEnabled() ? Models::user()::count() : null,
            'unattachedUserCount' => $settings->usersEnabled() ? Models::user()::whereDoesntHave('organizations')->count() : null,
        ]);
    }
}
