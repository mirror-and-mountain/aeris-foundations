<?php

namespace MM\Aeris\Alerts\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertSubscription;
use MM\Aeris\Alerts\Services\AlertSubscriptions;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Users\Models\User;

class AlertPreferencesController extends Controller
{
    /**
     * Show personal email preferences within an authorized organisation.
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
     * Update only the authenticated user's organisation-specific subscription.
     *
     * @param  Request  $request  Selected environment events.
     * @param  Organization  $organization  Authorized organisation.
     * @return RedirectResponse
     */
    public function updateOrganization(Request $request, Organization $organization): RedirectResponse
    {
        return $this->save($request, $request->user('web'), $organization->id);
    }

    /**
     * Update personal portal-wide preferences without permitting account impersonation.
     *
     * @param  Request  $request  Signed-in account.
     * @return RedirectResponse
     */
    public function updateAccount(Request $request): RedirectResponse
    {
        return $this->save($request, $request->user('web'), null);
    }

    /**
     * Let a super administrator manage the preferences shown on a user's edit page.
     *
     * @param  Request  $request  Authorized administrator.
     * @param  int  $user  Target account identifier.
     * @return RedirectResponse
     */
    public function updateUser(Request $request, int $user): RedirectResponse
    {
        abort_unless($request->user('web')->role === PortalRole::SuperAdmin, 403);

        return $this->save($request, Models::user()::findOrFail($user), null);
    }

    /**
     * Validate the entire selection, including an explicit empty opt-out selection.
     *
     * @param  Request  $request  Preference form.
     * @param  User  $user  Account receiving these emails.
     * @param  int|null  $organizationId  Null selects all currently accessible environments.
     * @return RedirectResponse
     */
    private function save(Request $request, User $user, ?int $organizationId): RedirectResponse
    {
        abort_unless(app(AlertSubscriptions::class)->canSubscribe($user, $organizationId), 404);
        $allowed = $organizationId === null && $user->role === PortalRole::SuperAdmin ? AlertType::cases() : AlertType::environments();
        $data = $request->validate([
            'events' => ['sometimes', 'array', 'max:'.count($allowed)],
            'events.*' => ['required', 'string', 'distinct', Rule::in(array_column($allowed, 'value'))],
            'user_id' => ['prohibited'], 'organization_id' => ['prohibited'],
        ]);
        AlertSubscription::updateOrCreate(['user_id' => $user->id, 'scope' => AlertSubscriptions::scope($organizationId)],
            ['organization_id' => $organizationId, 'events' => $data['events'] ?? []]);

        return back()->with('status', Copy::text('messages.alerts.preferences-saved'));
    }
}
