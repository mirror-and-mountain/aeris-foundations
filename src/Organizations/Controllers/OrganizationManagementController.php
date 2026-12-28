<?php

namespace MM\Aeris\Organizations\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\Alerts\Services\AlertRecipientGroups;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\CustomerPortal\Services\StripeCustomerForOrganization;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\BillingContact;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Organizations\Services\OrganizationLifecycle;
use MM\Aeris\Organizations\Services\RemoveOrganizationDomain;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\WorkerUsage;

class OrganizationManagementController extends Controller
{
    /**
     * Show members and management options for an organization.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @return View
     */
    public function show(Request $request, Organization $organization, WorkerUsage $workerUsage): View
    {
        $customerSettings = $request->routeIs('organizations.settings') && PortalSetting::current()->customer_portals_enabled;
        $notifications = $customerSettings
            ? AlertRecipientGroup::where('scope', AlertRecipientGroups::customerOrganizationScope($organization->id))->first() : null;
        $operatorNotifications = $request->routeIs('organizations.settings')
            ? AlertRecipientGroup::where('scope', AlertRecipientGroups::operatorOrganizationScope($organization->id))->first() : null;

        return view($request->user('web')->role === PortalRole::ViewOnly ? 'aeris::organizations.readonly' : 'aeris::organizations.show', [
            'organization' => $organization,
            'domains' => $organization->domains()->with('cloudflareHostname')->orderBy('hostname')->get(),
            'sites' => $organization->sites()->with('environments')->orderBy('title')->get(),
            'workerAssignments' => $organization->workerAssignments()->with('workerConnection')->get(),
            'workersInUse' => $request->routeIs('organizations.workers')
                ? $organization->workerAssignments()->pluck('worker_connection_id')->filter(fn ($id) => $workerUsage->hasSites((int) $id, $organization->id))->all()
                : [],
            'workers' => WorkerConnection::query()->select(['id', 'name', 'server_label'])->orderBy('name')->get(),
            'sshPending' => SiteEnvironment::where('ssh_reconcile_pending', true)
                ->whereHas('site', fn ($query) => $query->where('organization_id', $organization->id))->with('site')->get(),
            'customerMembers' => $request->routeIs('organizations.users')
                ? PortalMembership::where('organization_id', $organization->id)->with(['user', 'sites'])->get() : collect(),
            'customerInvitations' => $request->routeIs('organizations.users')
                ? PortalInvitation::where('organization_id', $organization->id)->whereNull('accepted_at')->where('expires_at', '>', now())->orderBy('email')->get() : collect(),
            'notificationEvents' => $notifications?->events ?? [],
            'notificationRecipients' => $notifications?->recipients ?? [],
            'operatorNotificationEvents' => $operatorNotifications?->events ?? [],
            'operatorNotificationRecipients' => $operatorNotifications?->recipients ?? [mb_strtolower((string) $request->user('web')->email)],
            'billingContactPending' => $customerSettings && PortalBillingAccount::where('organization_id', $organization->id)->exists()
                && app(StripeCustomerForOrganization::class)->pending($organization->id),
        ]);
    }

    /**
     * Show a customer record only through an organization the operator can access.
     *
     * @param  Organization  $organization  Scoped organization.
     * @param  int  $customer  Customer identifier.
     * @return View
     */
    public function showCustomer(Organization $organization, int $customer): View
    {
        $membership = PortalMembership::query()->where('organization_id', $organization->id)
            ->where('portal_user_id', $customer)->with(['user', 'sites'])->firstOrFail();

        return view('aeris::organizations.customer', [
            'organization' => $organization,
            'membership' => $membership,
        ]);
    }

    /**
     * Show a site belonging to an organization accessible to the user.
     *
     * @param  Organization  $organization
     * @param  string  $site
     * @return View
     */
    public function showSite(Organization $organization, string $site): View
    {
        return view('aeris::sites.show', [
            'organization' => $organization,
            'siteTableMode' => 'management',
            'backUrl' => route('organizations.show', $organization),
        ] + app(SiteEnvironmentOperations::class)->recordData($organization->sites()->findOrFail($site)));
    }

    /**
     * Update the organization's name and slug.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  OrganizationLifecycle  $lifecycle
     * @return RedirectResponse
     */
    public function updateDetails(Request $request, Organization $organization, OrganizationLifecycle $lifecycle): RedirectResponse
    {
        $lifecycle->update($organization->id, null, $lifecycle->details($request, $organization->id));

        return back()->with('status', Copy::text('messages.organizations.management.organization-updated'));
    }

    /**
     * Set the operator-controlled customer SSH policy and reconcile revocations.
     *
     * @param  Request  $request  Policy choice.
     * @param  Organization  $organization  Managed organization.
     * @param  OrganizationAccess  $access  Operator authorization boundary.
     * @param  CustomerSsh  $ssh  Reconciliation service.
     * @return RedirectResponse Confirmation or an explicit pending-revocation warning.
     */
    public function updateCustomerSsh(Request $request, Organization $organization, OrganizationAccess $access, CustomerSsh $ssh): RedirectResponse
    {
        $data = $request->validate(['allow_customer_ssh' => ['required', 'boolean']]);
        $ids = DB::transaction(function () use ($organization, $access, $ssh, $data): array {
            $org = $access->lockForManagement($organization->id, null);
            $ids = $ssh->markOrganization($organization->id);
            $org->forceFill(['allow_customer_ssh' => (bool) $data['allow_customer_ssh']])->saveOrFail();

            return $ids;
        });
        $failed = false;
        foreach ($ids as $id) {
            $failed = ! $ssh->reconcile($id) || $failed;
        }
        if ($failed) {
            return back()->withErrors(['ssh' => 'The policy was saved, but SSH access could not be reconciled on every worker. Access may still be active; retry is pending.']);
        }

        return back()->with('status', 'Customer SSH policy updated.');
    }

    /**
     * Set whether customer owners and site administrators may open VS Code editing on Development.
     *
     * @param  Request  $request  Policy choice.
     * @param  Organization  $organization  Managed organization.
     * @param  OrganizationAccess  $access  Operator authorization boundary.
     * @return RedirectResponse Confirmation.
     */
    public function updateCustomerVscode(Request $request, Organization $organization, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['allow_customer_vscode' => ['required', 'boolean']]);
        DB::transaction(fn () => $access->lockForManagement($organization->id, null)
            ->forceFill(['allow_customer_vscode' => (bool) $data['allow_customer_vscode']])->saveOrFail());

        return back()->with('status', Copy::text('pages.customer-portals.customer-vscode-saved'));
    }

    /**
     * Update customer MFA policy after confirming the operator's password.
     *
     * @param  Request  $request  Policy choice and operator password.
     * @param  Organization  $organization  Managed organization.
     * @param  OrganizationAccess  $access  Operator authorization boundary.
     * @return RedirectResponse Confirmation.
     */
    public function updateCustomerMfa(Request $request, Organization $organization, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate([
            'require_customer_mfa' => ['required', 'boolean'],
            'current_password' => ['required', 'string'],
        ]);
        if (! Hash::check($data['current_password'], $request->user('web')->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password was incorrect.']);
        }
        DB::transaction(fn () => $access->lockForManagement($organization->id, null)
            ->forceFill(['require_customer_mfa' => (bool) $data['require_customer_mfa']])->saveOrFail());

        return back()->with('status', 'Two-factor policy updated.');
    }

    /**
     * Save the customer billing contact and synchronize it with Stripe.
     *
     * @param  Request  $request  Billing contact form.
     * @param  Organization  $organization  Managed organization.
     * @param  OrganizationAccess  $access  Operator authorization boundary.
     * @param  BillingContact  $contact  Contact validation and normalization.
     * @return RedirectResponse Synchronization result.
     */
    public function updateCustomerBillingContact(Request $request, Organization $organization, OrganizationAccess $access, BillingContact $contact): RedirectResponse
    {
        $data = $request->validate($contact->rules());
        DB::transaction(fn () => $access->lockForManagement($organization->id, null)
            ->forceFill($contact->normalize($data) + ['billing_contact_updated_at' => now()])->saveOrFail());

        return back()->with('status', app(StripeCustomerForOrganization::class)->syncContactMessage($organization->id));
    }

    /**
     * Save the operator recipients and opt-in site notifications for one organization.
     *
     * @param  Request  $request  Recipients and selected events.
     * @param  Organization  $organization  Managed organization.
     * @param  OrganizationAccess  $access  Operator authorization boundary.
     * @param  AlertRecipientGroups  $groups  Recipient validation and persistence.
     * @return RedirectResponse Confirmation.
     */
    public function updateOperatorAlerts(Request $request, Organization $organization, OrganizationAccess $access, AlertRecipientGroups $groups): RedirectResponse
    {
        $data = $groups->validate($request, AlertType::environments());
        DB::transaction(function () use ($organization, $access, $groups, $data): void {
            $access->lockForManagement($organization->id, null);
            $groups->save(AlertRecipientGroups::operatorOrganizationScope($organization->id), $data,
                ['organization_id' => $organization->id, 'portal_membership_id' => null, 'audience' => 'operator']);
        });

        return back()->with('status', Copy::text('messages.alerts.preferences-saved'));
    }

    /**
     * Save the owners' shared customer notifications for the whole organization.
     *
     * @param  Request  $request  Recipients and selected events.
     * @param  Organization  $organization  Managed organization.
     * @param  OrganizationAccess  $access  Operator authorization boundary.
     * @param  AlertRecipientGroups  $groups  Recipient validation and persistence.
     * @return RedirectResponse Confirmation.
     */
    public function updateCustomerAlerts(Request $request, Organization $organization, OrganizationAccess $access, AlertRecipientGroups $groups): RedirectResponse
    {
        $data = $groups->validate($request, AlertType::customerOrganization());
        DB::transaction(function () use ($organization, $access, $groups, $data): void {
            $access->lockForManagement($organization->id, null);
            $groups->save(AlertRecipientGroups::customerOrganizationScope($organization->id), $data,
                ['organization_id' => $organization->id, 'portal_membership_id' => null, 'audience' => 'customer']);
        });

        return back()->with('status', Copy::text('messages.alerts.preferences-saved'));
    }

    /**
     * Remove an unused domain after confirmed managed-hostname cleanup.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  int  $domain
     * @param  RemoveOrganizationDomain  $remover
     * @return RedirectResponse
     */
    public function removeDomain(Request $request, Organization $organization, int $domain, RemoveOrganizationDomain $remover): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $remover->remove($organization->id, $domain, null, $data['confirmation']);

        return back()->with('status', Copy::text('pages.organizations.domains.removed'));
    }

    /**
     * Delete an organization after explicit confirmation.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  OrganizationLifecycle  $lifecycle
     * @return RedirectResponse
     */
    public function destroy(Request $request, Organization $organization, OrganizationLifecycle $lifecycle): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'delete_last_accounts' => ['prohibited']]);
        $lifecycle->delete($organization->id, null, $data['confirmation']);

        return redirect()->route('organizations.index')->with('organization_created', 'Organization deleted. User accounts were retained.');
    }
}
