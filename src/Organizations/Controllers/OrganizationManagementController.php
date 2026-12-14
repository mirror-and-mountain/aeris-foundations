<?php

namespace MM\Aeris\Organizations\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Organizations\Services\OrganizationLifecycle;
use MM\Aeris\Organizations\Services\RemoveOrganizationDomain;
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
        ]);
    }

    /**
     * Show a site belonging to an organization accessible to the user.
     *
     * @param  Organization  $organization
     * @param  int  $site
     * @return View
     */
    public function showSite(Organization $organization, int $site): View
    {
        return view('aeris::sites.show', [
            'organization' => $organization,
            'siteTableMode' => 'management',
            'backUrl' => route('organizations.show', $organization),
            'localSite' => false,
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
     * Set an operator-defined domain claim limit without deleting existing claims.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  OrganizationAccess  $access
     * @return RedirectResponse|JsonResponse
     */
    public function updateLimits(Request $request, Organization $organization, OrganizationAccess $access): RedirectResponse|JsonResponse
    {
        $token = $request->attributes->get(ApiToken::class);
        abort_if($token instanceof ApiToken && $token->organization_id !== null, 403);
        $data = $request->validate([
            'domain_limit' => ['nullable', 'integer', 'between:0,100000'],
            'site_limit' => ['sometimes', 'nullable', 'integer', 'between:0,100000'],
        ]);
        DB::transaction(function () use ($organization, $data, $access): void {
            $values = ['domain_limit' => $data['domain_limit'] ?? null];
            if (array_key_exists('site_limit', $data)) {
                $values['site_limit'] = $data['site_limit'];
            }
            $access->lockForManagement($organization->id, null)->update($values);
        });

        return $this->mutationSuccess($request, Copy::text('messages.organizations.management.organization-limits-updated-existing-domains-were-retained'));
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
