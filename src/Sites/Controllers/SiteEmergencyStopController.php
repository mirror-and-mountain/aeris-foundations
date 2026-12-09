<?php

namespace MM\Aeris\Sites\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\SiteEmergencyStop;

class SiteEmergencyStopController extends Controller
{
    public function __invoke(Request $request, SiteEmergencyStop $stop): RedirectResponse
    {
        $site = $this->site($request);
        $request->validate(['confirmation' => ['required', 'string', Rule::in([$site->slug])]]);
        if (! Schema::hasColumn('sites', 'emergency_stop_requested_at')
            || ! Schema::hasColumn('sites', 'emergency_stop_results')
            || ! Schema::hasColumn('site_sync_runs', 'operation_generation')
            || ! Schema::hasColumn('site_recoveries', 'operation_generation')
            || ! Schema::hasColumn('site_backups', 'transfer_cancel_requested_at')) {
            return back()->withErrors(['emergency_stop' => 'Emergency stop is unavailable until the portal database update has completed. Nothing was stopped.']);
        }
        $results = $stop->stop($site);
        $confirmed = $results !== [] && collect($results)->every(fn ($result) => $result['state'] === 'confirmed');

        return back()->with('status_type', 'warning')->with('status', $confirmed
            ? 'Workers confirmed their containers stopped. Portal transfers and interrupted data still require inspection.'
            : 'Stop was requested, but one or more placements remain unconfirmed. Inspect the results below.');
    }

    public function check(Request $request, SiteEmergencyStop $stop): RedirectResponse
    {
        $site = $this->site($request);
        $results = $stop->check($site);

        return back()->with('status_type', 'warning')->with('status', $results === []
            ? 'No worker placements are recorded. Inspect this site manually; nothing was confirmed.'
            : 'Worker observations were refreshed. This does not release the site or confirm portal transfers have stopped.');
    }

    /**
     * Retry stops using current worker inspection rather than historical confirmation.
     *
     * @param  Request  $request  Authorized site confirmation.
     * @param  SiteEmergencyStop  $stop  Emergency coordinator.
     * @return RedirectResponse Current stop guidance.
     */
    public function retry(Request $request, SiteEmergencyStop $stop): RedirectResponse
    {
        $site = $this->site($request);
        $request->validate(['confirmation' => ['required', 'string', Rule::in([$site->slug])]]);
        $results = $stop->retry($site);

        return back()->with('status_type', 'warning')->with('status', $results === []
            ? 'No worker placements are recorded. No stop requests were sent.'
            : 'Stop status was rechecked and stop requests sent where needed. Review each placement, then use Inspect and release after inspecting data and portal requests.');
    }

    public function release(Request $request, SiteEmergencyStop $stop): RedirectResponse
    {
        $site = $this->site($request);
        $request->validate(['confirmation' => ['required', 'string', Rule::in([$site->slug])], 'inspected' => ['accepted']]);
        $result = $stop->release($site);
        if (! $result['released']) {
            return back()->withErrors(['emergency_stop' => $result['message']]);
        }

        return back()->with('status_type', 'warning')->with('status', $result['message']);
    }

    private function site(Request $request): Site
    {
        abort_unless($request->user('web')?->role === PortalRole::SuperAdmin, 403);
        $site = Site::findOrFail($request->route('site'));
        if ($request->route('organization') !== null) {
            abort_unless($site->organization_id === (int) $request->route('organization'), 404);
        } else {
            abort_unless($site->organization_id === null, 404);
        }

        return $site;
    }
}
