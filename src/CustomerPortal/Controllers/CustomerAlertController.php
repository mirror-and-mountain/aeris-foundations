<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\CustomerPortal\Models\CustomerAlertSubscription;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class CustomerAlertController extends Controller
{
    /**
     * Show personal alert preferences for authorized organization sites.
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
        $subscription = CustomerAlertSubscription::where('portal_membership_id', $membership->id)->first();

        return view('aeris::customer.alerts', [
            'organization' => $membership->organization,
            'membership' => $membership,
            'sites' => $access->sites($membership)->orderBy('title')->get(),
            'selectedEvents' => $subscription?->events ?? [],
            'selectedSites' => $subscription?->sites()->pluck('sites.id')->all() ?? [],
            'customer' => $request->user('customer'),
        ]);
    }

    /**
     * Save the customer's event and authorized site selections.
     *
     * @param  Request  $request  Preference form.
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership and site authorization.
     * @return RedirectResponse
     */
    public function update(Request $request, int $organization, CustomerAccess $access): RedirectResponse
    {
        $data = $request->validate([
            'events' => ['sometimes', 'array', 'max:'.count(AlertType::environments())],
            'events.*' => ['required', 'string', 'distinct', Rule::in(array_column(AlertType::environments(), 'value'))],
            'site_ids' => ['sometimes', 'array'],
            'site_ids.*' => ['required', 'integer', 'distinct'],
            'user_id' => ['prohibited'], 'portal_user_id' => ['prohibited'], 'organization_id' => ['prohibited'],
            'portal_membership_id' => ['prohibited'],
        ]);
        DB::transaction(function () use ($request, $organization, $access, $data): void {
            Models::organization()::whereKey($organization)->lockForUpdate()->firstOrFail();
            $membership = $access->membership($request, $organization);
            abort_unless(in_array($membership->role, ['owner', 'site_admin'], true), 403);
            $siteIds = array_map('intval', $data['site_ids'] ?? []);
            if ($access->sites($membership)->whereIn('id', $siteIds)->count() !== count($siteIds)) {
                throw ValidationException::withMessages(['site_ids' => Copy::text('messages.alerts.customer-invalid-sites')]);
            }
            $subscription = CustomerAlertSubscription::updateOrCreate(['portal_membership_id' => $membership->id],
                ['events' => $data['events'] ?? []]);
            $subscription->sites()->sync($siteIds);
        });

        return back()->with('status', Copy::text('messages.alerts.preferences-saved'));
    }
}
