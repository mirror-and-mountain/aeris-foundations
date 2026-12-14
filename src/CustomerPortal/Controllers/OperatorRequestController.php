<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\OrganizationSiteProvisioner;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteProvisioningFailed;
use MM\Aeris\Support\Models;

class OperatorRequestController extends Controller
{
    /**
     * List durable requests for authorized operators.
     *
     * @return View
     */
    public function index(): View
    {
        return view('aeris::customer.operator-requests', ['requests' => PortalSiteRequest::with('organization')->whereDoesntHave('purchase')->latest()->get()]);
    }

    /**
     * Show requested terms and assigned workers for manual review.
     *
     * @param  int  $siteRequest  Request identifier.
     * @return View|RedirectResponse
     */
    public function show(int $siteRequest): View|RedirectResponse
    {
        $record = PortalSiteRequest::with('organization')->findOrFail($siteRequest);
        if ($record->purchase) {
            return redirect()->route('customer-orders.show', $record->purchase->id);
        }

        return view('aeris::customer.operator-request', ['siteRequest' => $record,
            'workers' => $record->organization->workerAssignments()->with('workerConnection')->get(),
            'plans' => PortalPlan::where('enabled', true)->whereNull('archived_at')->orderBy('name')->get()]);
    }

    /**
     * List purchases separately from manually reviewed requests.
     *
     * @return View
     */
    public function orders(): View
    {
        return view('aeris::customer.operator-orders', ['orders' => PortalPurchase::with(['organization', 'siteRequest'])->latest()->get()]);
    }

    /**
     * Show a purchase and its durable payment and provisioning status.
     *
     * @param  int  $purchase  Purchase identifier.
     * @return View
     */
    public function order(int $purchase): View
    {
        $order = PortalPurchase::with(['organization', 'siteRequest'])->findOrFail($purchase);

        return view('aeris::customer.operator-request', ['siteRequest' => $order->siteRequest, 'order' => $order,
            'workers' => collect(), 'plans' => collect()]);
    }

    /**
     * Expire an unpaid order before releasing its capacity reservation.
     *
     * @param  int  $purchase  Purchase identifier.
     * @param  CustomerFulfillment  $fulfillment  Durable checkout cancellation.
     * @return RedirectResponse
     */
    public function cancelOrder(Request $request, int $purchase, CustomerFulfillment $fulfillment): RedirectResponse
    {
        $order = PortalPurchase::findOrFail($purchase);
        abort_unless(in_array($order->state, ['checkout', 'checkout_uncertain', 'holding', 'release_pending', 'released', 'unavailable', 'cancelled'], true), 409);
        $cancelled = $fulfillment->cancelOrder($order->id, function () use ($request): void {
            $operator = Models::user()::whereKey($request->user('web')->id)->lockForUpdate()->firstOrFail();
            abort_unless($operator->role === PortalRole::SuperAdmin, 403);
        });
        if (! $cancelled) {
            return back()->withErrors(['checkout' => 'Cancellation or capacity release could not be confirmed. Check this order before retrying.']);
        }

        return back()->with('status', 'Order cancelled and held capacity released.');
    }

    /**
     * Update a pending manual request's plan and billing period.
     *
     * @param  Request  $request  Selected plan and period.
     * @param  int  $siteRequest  Request identifier.
     * @return RedirectResponse
     */
    public function updatePlan(Request $request, int $siteRequest): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', 'integer', 'min:1'], 'period' => ['required', 'in:monthly,yearly']]);
        DB::transaction(function () use ($siteRequest, $data): void {
            $record = PortalSiteRequest::lockForUpdate()->findOrFail($siteRequest);
            abort_unless($record->status === 'pending' && $record->site_id === null && ! $record->purchase()->exists(), 409);
            $plan = PortalPlan::whereKey($data['plan'])->where('enabled', true)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
            $snapshot = $plan->snapshot();
            $price = $snapshot[$data['period'].'_price'];
            if ($price === null) {
                throw ValidationException::withMessages(['period' => 'That billing period is not available for this plan.']);
            }
            $snapshot['period'] = $data['period'];
            $snapshot['price'] = $price;
            $changed = $record->plan_snapshot !== $snapshot;
            $record->update(['portal_plan_id' => $plan->id, 'plan_snapshot' => $snapshot,
                'terms_approval_required' => $record->terms_approval_required || $changed,
                'terms_approved_by' => $changed ? null : $record->terms_approved_by,
                'terms_approved_at' => $changed ? null : $record->terms_approved_at,
                'approved_terms_token' => $changed ? null : $record->approved_terms_token]);
        });

        return back()->with('status', 'Request plan updated.');
    }

    /**
     * Cancel a pending manual request without discarding its history.
     *
     * @param  int  $siteRequest  Request identifier.
     * @return RedirectResponse
     */
    public function cancel(int $siteRequest): RedirectResponse
    {
        DB::transaction(function () use ($siteRequest): void {
            $record = PortalSiteRequest::lockForUpdate()->findOrFail($siteRequest);
            abort_unless($record->status === 'pending' && $record->site_id === null && ! $record->purchase()->exists(), 409);
            $record->update(['status' => 'cancelled']);
        });

        return back()->with('status', 'Site request cancelled.');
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
            abort_unless($record->status === 'pending' && $record->site_id === null && ! $record->purchase()->exists(), 409);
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
        abort_unless($record->status === 'pending' && $record->site_id === null && ! $record->purchase()->exists(), 409);
        if ($record->terms_approval_required) {
            throw ValidationException::withMessages(['plan' => 'The customer must approve the revised plan before provisioning.']);
        }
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
                reserved: function (Site $site) use ($record, $terms): void {
                    $current = PortalSiteRequest::whereKey($record->id)->lockForUpdate()->firstOrFail();
                    abort_unless($current->status === 'pending' && $current->site_id === null
                        && ! $current->terms_approval_required
                        && $current->plan_snapshot === $terms && ! $current->purchase()->exists(), 409);
                    $current->update(['site_id' => $site->id, 'status' => 'provisioning']);
                });
        } catch (SiteProvisioningFailed $exception) {
            PortalSiteRequest::whereKey($record->id)->update(['status' => 'recovery_required',
                'review_note' => $exception->routing ? 'Worker accepted the site; routing needs reconciliation.' : 'Worker outcome is unknown. Inspect the retained site before retrying.']);

            return back()->withErrors(['worker' => $exception->getMessage()]);
        }
        $settings = app(CustomerSettings::class)->values();
        PortalSiteRequest::whereKey($record->id)->update(['status' => 'submitted', 'billing_status' => 'setup_pending',
            'invoice_due_days' => $settings['invoice_due_days'] ?? 14, 'billing_retry_at' => now()]);

        return redirect()->route('customer-requests.show', $record->id)
            ->with('status', 'Provisioning was accepted. Check the site status; it is not necessarily ready yet.');
    }
}
