<?php

namespace MM\Aeris\Alerts\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\Alerts\Services\AlertRecipientGroups;
use MM\Aeris\Alerts\Services\AlertSubscriptions;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Copy;

class AlertPreferencesController extends Controller
{
    /**
     * Show operator email preferences within an authorized organisation.
     *
     * @param  Request  $request  Authenticated account.
     * @param  Organization  $organization  Scoped organisation.
     * @return View
     */
    public function organization(Request $request, Organization $organization): View
    {
        abort_unless(app(AlertSubscriptions::class)->canSubscribe($request->user('web'), $organization->id), 404);

        return view('aeris::organizations.alerts', ['organization' => $organization]);
    }

    /**
     * Update the operator-managed organisation subscription.
     *
     * @param  Request  $request  Selected environment events.
     * @param  Organization  $organization  Authorized organisation.
     * @return RedirectResponse
     */
    public function updateOrganization(Request $request, Organization $organization): RedirectResponse
    {
        $user = $request->user('web');
        abort_unless($user->role !== PortalRole::ViewOnly && app(AlertSubscriptions::class)->canSubscribe($user, $organization->id), 403);
        $data = app(AlertRecipientGroups::class)->validate($request, AlertType::environments());
        AlertRecipientGroup::updateOrCreate(['scope' => 'operator:'.$organization->id], [
            'organization_id' => $organization->id, 'audience' => 'operator',
            'events' => $data['events'], 'recipients' => $data['recipients'],
        ]);

        return back()->with('status', Copy::text('messages.alerts.preferences-saved'));
    }

    /**
     * Send the former Email alerts tab to its section on the Mail tab.
     *
     * @return RedirectResponse
     */
    public function portal(): RedirectResponse
    {
        return redirect()->to(route('settings.mail').'#email-alerts');
    }

    /**
     * Update portal-wide operator email notification settings.
     *
     * @param  Request  $request  Signed-in account.
     * @return RedirectResponse
     */
    public function updatePortal(Request $request): RedirectResponse
    {
        abort_unless($request->user('web')->role === PortalRole::SuperAdmin, 403);
        $data = app(AlertRecipientGroups::class)->validate($request, AlertType::operator());
        AlertRecipientGroup::updateOrCreate(['scope' => 'operator:portal'], [
            'organization_id' => null, 'audience' => 'operator',
            'events' => $data['events'], 'recipients' => $data['recipients'],
        ]);

        return back()->with('status', Copy::text('messages.alerts.preferences-saved'));
    }
}
