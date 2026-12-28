<?php

namespace MM\Aeris\Alerts\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertRecipientGroups;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;

class AlertPreferencesController extends Controller
{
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
     * Update portal-wide operator recipients and opt-in notifications.
     *
     * @param  Request  $request  Signed-in account.
     * @return RedirectResponse
     */
    public function updatePortal(Request $request): RedirectResponse
    {
        abort_unless($request->user('web')->role === PortalRole::SuperAdmin, 403);
        $groups = app(AlertRecipientGroups::class);
        $groups->save(AlertRecipientGroups::operatorPortalScope(),
            $groups->validate($request, AlertType::portalOptional()), ['organization_id' => null, 'audience' => 'operator']);

        return back()->with('status', Copy::text('messages.alerts.preferences-saved'));
    }
}
