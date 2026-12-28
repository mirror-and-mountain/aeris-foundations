<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertRecipientGroups;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class CustomerAlertController extends Controller
{
    /**
     * Redirect the former alert page to the organization's notification settings.
     *
     * @param  Request  $request  Authenticated customer request.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership authorization.
     * @return RedirectResponse
     */
    public function show(Request $request, string $organization, CustomerAccess $access): RedirectResponse
    {
        $access->membership($request, $organization, true);

        return redirect(route('customer.organizations.settings', ['organization' => $organization, 'section' => 'notifications']).'#notifications');
    }

    /**
     * Save the owners' shared notifications covering the whole organization.
     *
     * @param  Request  $request  Preference form.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership authorization.
     * @return RedirectResponse
     */
    public function update(Request $request, string $organization, CustomerAccess $access): RedirectResponse
    {
        $groups = app(AlertRecipientGroups::class);
        $data = $groups->validate($request, AlertType::customerOrganization());
        DB::transaction(function () use ($request, $organization, $access, $groups, $data): void {
            Models::organization()::whereKey($organization)->lockForUpdate()->firstOrFail();
            $access->membership($request, $organization, true);
            $groups->save(AlertRecipientGroups::customerOrganizationScope($organization), $data,
                ['organization_id' => $organization, 'portal_membership_id' => null, 'audience' => 'customer']);
        });

        return back()->with('status', Copy::text('messages.alerts.preferences-saved'));
    }

    /**
     * Save site alerts: shared between owners, personal for site administrators.
     *
     * @param  Request  $request  Preference form.
     * @param  string  $organization  Organization identifier.
     * @param  string  $site  Site identifier.
     * @param  CustomerAccess  $access  Membership and site authorization.
     * @return RedirectResponse
     */
    public function updateSite(Request $request, string $organization, string $site, CustomerAccess $access): RedirectResponse
    {
        $data = app(AlertRecipientGroups::class)->validate($request, AlertType::organizationEnvironments());
        DB::transaction(function () use ($request, $organization, $site, $access, $data): void {
            Models::organization()::whereKey($organization)->lockForUpdate()->firstOrFail();
            $membership = $access->membership($request, $organization);
            abort_unless(in_array($membership->role, ['owner', 'site_admin'], true), 403);
            $record = $access->sites($membership)->findOrFail($site);
            app(AlertRecipientGroups::class)->save(AlertRecipientGroups::customerSiteScope($membership, $record->id), $data, [
                'organization_id' => $organization, 'portal_membership_id' => $membership->role === 'site_admin' ? $membership->id : null,
                'audience' => 'customer',
            ], $record->id);
        });

        return redirect(route('customer.sites.show', [$organization, $site]).'#site-alerts')
            ->with('status', Copy::text('messages.alerts.preferences-saved'));
    }
}
