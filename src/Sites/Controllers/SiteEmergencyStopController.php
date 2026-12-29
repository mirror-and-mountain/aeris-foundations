<?php

namespace MM\Aeris\Sites\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\IssueActions;
use MM\Aeris\Sites\Services\SiteEmergencyStop;
use MM\Aeris\Support\Copy;

class SiteEmergencyStopController extends Controller
{
    /**
     * Stop every operation on a site after the operator types its slug.
     *
     * @param  Request  $request  Authorized site confirmation.
     * @param  SiteEmergencyStop  $stop  Emergency coordinator.
     * @return RedirectResponse Stop outcome.
     */
    public function __invoke(Request $request, SiteEmergencyStop $stop): RedirectResponse
    {
        $site = $this->site($request);
        $request->validate(['confirmation' => ['required', 'string', Rule::in([$site->slug])]]);
        $results = $stop->stop($site);
        $confirmed = collect($results)->every(fn ($result) => $result['state'] === 'confirmed');

        return back()->with('status_type', 'warning')->with('status', Copy::text($confirmed
            ? 'pages.shared.issues.emergency.stopped'
            : 'pages.shared.issues.emergency.stop-unconfirmed'));
    }

    /**
     * Refresh each placement's stop confirmation from the worker.
     *
     * @param  Request  $request  Authorized request.
     * @param  SiteEmergencyStop  $stop  Emergency coordinator.
     * @return RedirectResponse Refreshed observations.
     */
    public function check(Request $request, SiteEmergencyStop $stop): RedirectResponse
    {
        $results = $stop->check($this->site($request));
        $confirmed = collect($results)->every(fn ($result) => $result['state'] === 'confirmed');

        return back()->with('status_type', $confirmed ? 'success' : 'warning')->with('status', Copy::text($confirmed
            ? 'pages.shared.issues.emergency.inspected'
            : 'pages.shared.issues.emergency.stop-unconfirmed'));
    }

    /**
     * Resend stop requests to placements that have not confirmed.
     *
     * @param  Request  $request  Authorized request.
     * @param  SiteEmergencyStop  $stop  Emergency coordinator.
     * @return RedirectResponse Current stop guidance.
     */
    public function retry(Request $request, SiteEmergencyStop $stop): RedirectResponse
    {
        $results = $stop->retry($this->site($request));
        $confirmed = collect($results)->every(fn ($result) => $result['state'] === 'confirmed');

        return back()->with('status_type', 'warning')->with('status', Copy::text($confirmed
            ? 'pages.shared.issues.emergency.stopped'
            : 'pages.shared.issues.emergency.stop-unconfirmed'));
    }

    /**
     * Confirm the workers stopped and release the site, pausing interrupted operations.
     *
     * @param  Request  $request  Authorized request with optional queue restart attestation.
     * @param  SiteEmergencyStop  $stop  Emergency coordinator.
     * @return RedirectResponse Release outcome, flagging when attestation is needed.
     */
    public function release(Request $request, SiteEmergencyStop $stop): RedirectResponse
    {
        $site = $this->site($request);
        $request->validate(['attested' => ['sometimes', 'accepted']]);
        $result = $stop->checkAndRelease($site, $request->boolean('attested'));
        if (! $result['released']) {
            return back()->with('emergency_unproven', $result['unproven'])
                ->withErrors(['emergency_stop' => $result['message']]);
        }

        return back()->with('status_type', 'success')->with('status', $result['message']);
    }

    /**
     * Resolve the route site for a SuperAdmin.
     *
     * @param  Request  $request  Routed request.
     * @return Site Site in the routed organization.
     */
    private function site(Request $request): Site
    {
        abort_unless(IssueActions::forRequest($request)->permitted('emergency.release'), 403);
        $site = Site::findOrFail($request->route('site'));
        abort_unless($site->organization_id === (string) $request->route('organization'), 404);

        return $site;
    }
}
