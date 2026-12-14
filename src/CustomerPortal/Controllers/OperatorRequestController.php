<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\OrganizationSiteProvisioner;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteProvisioningFailed;

class OperatorRequestController extends Controller
{
    /**
     * List durable requests for authorized operators.
     *
     * @return View
     */
    public function index(): View
    {
        return view('aeris::customer.operator-requests', ['requests' => PortalSiteRequest::with('organization')->latest()->get()]);
    }

    /**
     * Show requested terms and assigned workers for manual review.
     *
     * @param  int  $siteRequest  Request identifier.
     * @return View
     */
    public function show(int $siteRequest): View
    {
        $record = PortalSiteRequest::with('organization')->findOrFail($siteRequest);

        return view('aeris::customer.operator-request', ['siteRequest' => $record,
            'workers' => $record->organization->workerAssignments()->with('workerConnection')->get()]);
    }

    /**
     * Decline a pending request without deleting its terms.
     *
     * @param  Request  $request  Optional review note.
     * @param  int  $siteRequest  Request identifier.
     * @return RedirectResponse
     */
    public function reject(Request $request, int $siteRequest): RedirectResponse
    {
        $data = $request->validate(['review_note' => ['nullable', 'string', 'max:2000']]);
        DB::transaction(function () use ($siteRequest, $data): void {
            $record = PortalSiteRequest::lockForUpdate()->findOrFail($siteRequest);
            abort_unless($record->status === 'pending', 409);
            $record->update(['status' => 'rejected', 'review_note' => $data['review_note'] ?? null]);
        });

        return back()->with('status', 'Request rejected.');
    }

    /**
     * Provision the requested snapshot with a worker selected by the operator.
     *
     * @param  Request  $request  Worker and one-time administrator password.
     * @param  int  $siteRequest  Request identifier.
     * @param  OrganizationSiteProvisioner  $provisioner  Shared site creation service.
     * @return RedirectResponse
     */
    public function provision(Request $request, int $siteRequest, OrganizationSiteProvisioner $provisioner): RedirectResponse
    {
        $data = $request->validate([
            'worker_connection_id' => ['required', 'integer', 'min:1'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
            'backup_location' => ['sometimes', 'required', 'string'],
        ]);
        if (strlen($data['password']) > 256) {
            throw ValidationException::withMessages(['password' => 'The password must be at most 256 bytes.']);
        }
        $record = PortalSiteRequest::with('organization')->findOrFail($siteRequest);
        abort_unless($record->status === 'pending', 409);
        $terms = $record->plan_snapshot;
        $environments = $terms['environments'] ?? [];
        $plan = [];
        foreach ($environments as $name => $size) {
            if (! is_array($size) || ! is_string($size['name'] ?? null) || ! is_array($size['allocation'] ?? null)) {
                throw ValidationException::withMessages(['plan' => 'The recorded plan is invalid. Inspect the request before provisioning.']);
            }
            $plan[$name] = $size['allocation'];
        }
        if (! ResourcePlans::valid($plan)) {
            throw ValidationException::withMessages(['plan' => 'The recorded plan is invalid. Inspect the request before provisioning.']);
        }
        $environment = collect(['development', 'production', 'staging'])->first(fn ($name) => isset($plan[$name]));
        $input = ['slug' => $record->slug, 'title' => $record->title, 'environment' => $environment,
            'worker_connection_id' => $data['worker_connection_id'], 'admin_user' => $record->admin_user,
            'admin_email' => $record->admin_email, 'password' => $data['password']];
        if (array_key_exists('backup_location', $data)) {
            $input['backup_location'] = $data['backup_location'];
        }
        try {
            $site = $provisioner->create($record->organization, $input, $plan, $environments[$environment],
                reserved: function (Site $site) use ($record): void {
                    $current = PortalSiteRequest::whereKey($record->id)->lockForUpdate()->firstOrFail();
                    abort_unless($current->status === 'pending' && $current->site_id === null, 409);
                    $current->update(['site_id' => $site->id, 'status' => 'provisioning']);
                });
        } catch (SiteProvisioningFailed $exception) {
            PortalSiteRequest::whereKey($record->id)->update(['status' => 'recovery_required',
                'review_note' => $exception->routing ? 'Worker accepted the site; routing needs reconciliation.' : 'Worker outcome is unknown. Inspect the retained site before retrying.']);

            return back()->withErrors(['worker' => $exception->getMessage()]);
        }
        PortalSiteRequest::whereKey($record->id)->update(['status' => 'submitted']);

        return redirect()->route('customer-requests.show', $record->id)
            ->with('status', 'Provisioning was accepted. Check the site status; it is not necessarily ready yet.');
    }
}
