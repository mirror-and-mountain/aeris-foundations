<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\Alerts\Services\AlertRecipientGroups;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class CustomerAlertController extends Controller
{
    /**
     * Redirect the former billing alert page to organization settings.
     *
     * @param  Request  $request  Authenticated customer request.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership authorization.
     * @return RedirectResponse
     */
    public function show(Request $request, string $organization, CustomerAccess $access): RedirectResponse
    {
        $access->membership($request, $organization, true);

        return redirect(route('customer.organizations.settings', ['organization' => $organization, 'section' => 'billing']).'#billing-alerts');
    }

    /**
     * Save the owners' billing alert recipients and events.
     *
     * @param  Request  $request  Preference form.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership authorization.
     * @return RedirectResponse
     */
    public function update(Request $request, string $organization, CustomerAccess $access): RedirectResponse
    {
        $data = app(AlertRecipientGroups::class)->validate($request, AlertType::billingEvents());
        DB::transaction(function () use ($request, $organization, $access, $data): void {
            Models::organization()::whereKey($organization)->lockForUpdate()->firstOrFail();
            $access->membership($request, $organization, true);
            app(AlertRecipientGroups::class)->saveCustomerBilling($organization, $data);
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
        $data = app(AlertRecipientGroups::class)->validate($request, AlertType::environments());
        DB::transaction(function () use ($request, $organization, $site, $access, $data): void {
            Models::organization()::whereKey($organization)->lockForUpdate()->firstOrFail();
            $membership = $access->membership($request, $organization);
            abort_unless(in_array($membership->role, ['owner', 'site_admin'], true), 403);
            $record = $access->sites($membership)->findOrFail($site);
            $group = AlertRecipientGroup::updateOrCreate(['scope' => AlertRecipientGroups::customerSiteScope($membership, $record->id)], [
                'organization_id' => $organization, 'portal_membership_id' => $membership->role === 'site_admin' ? $membership->id : null,
                'audience' => 'customer', 'events' => $data['events'], 'recipients' => $data['recipients'],
            ]);
            $group->sites()->sync([$record->id]);
        });

        return redirect(route('customer.sites.show', [$organization, $site]).'#site-alerts')
            ->with('status', Copy::text('messages.alerts.preferences-saved'));
    }
}
