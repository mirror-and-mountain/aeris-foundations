<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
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
     * Show shared owner or personal site administrator alert preferences.
     *
     * @param  Request  $request  Authenticated customer request.
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership and site authorization.
     * @return View
     */
    public function show(Request $request, int $organization, CustomerAccess $access): View
    {
        $membership = $access->membership($request, $organization);
        abort_unless(in_array($membership->role, ['owner', 'site_admin'], true), 403);
        $scope = $membership->role === 'owner' ? 'customer:'.$organization : 'customer-member:'.$membership->id;
        $subscription = AlertRecipientGroup::where('scope', $scope)->first();

        return view('aeris::customer.alerts', [
            'organization' => $membership->organization,
            'membership' => $membership,
            'sites' => $access->sites($membership)->orderBy('title')->get(),
            'selectedEvents' => $subscription?->events ?? [],
            'selectedSites' => $subscription?->sites()->pluck('sites.id')->all() ?? [],
            'recipients' => $subscription?->recipients ?? [],
            'customer' => $request->user('customer'),
        ]);
    }

    /**
     * Save explicit recipients and authorized site and event selections.
     *
     * @param  Request  $request  Preference form.
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership and site authorization.
     * @return RedirectResponse
     */
    public function update(Request $request, int $organization, CustomerAccess $access): RedirectResponse
    {
        $data = app(AlertRecipientGroups::class)->validate($request, AlertType::environments());
        $sites = $request->validate([
            'site_ids' => ['sometimes', 'array'],
            'site_ids.*' => ['required', 'integer', 'distinct'],
            'user_id' => ['prohibited'], 'portal_user_id' => ['prohibited'], 'organization_id' => ['prohibited'],
            'portal_membership_id' => ['prohibited'],
        ]);
        DB::transaction(function () use ($request, $organization, $access, $data, $sites): void {
            Models::organization()::whereKey($organization)->lockForUpdate()->firstOrFail();
            $membership = $access->membership($request, $organization);
            abort_unless(in_array($membership->role, ['owner', 'site_admin'], true), 403);
            $siteIds = array_map('intval', $sites['site_ids'] ?? []);
            if ($access->sites($membership)->whereIn('id', $siteIds)->count() !== count($siteIds)) {
                throw ValidationException::withMessages(['site_ids' => Copy::text('messages.alerts.customer-invalid-sites')]);
            }
            $scope = $membership->role === 'owner' ? 'customer:'.$organization : 'customer-member:'.$membership->id;
            $subscription = AlertRecipientGroup::updateOrCreate(['scope' => $scope], [
                'organization_id' => $organization, 'portal_membership_id' => $membership->role === 'site_admin' ? $membership->id : null,
                'audience' => 'customer', 'events' => $data['events'], 'recipients' => $data['recipients'],
            ]);
            $subscription->sites()->sync($siteIds);
        });

        return back()->with('status', Copy::text('messages.alerts.preferences-saved'));
    }
}
