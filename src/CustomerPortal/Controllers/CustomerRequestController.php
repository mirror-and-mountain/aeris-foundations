<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Models;
use Throwable;

class CustomerRequestController extends Controller
{
    /**
     * List requests for organizations the customer owns.
     *
     * @param  Request  $request  Authenticated customer.
     * @return View
     */
    public function index(Request $request): View
    {
        $organizations = $request->user('customer')->memberships()->where('role', 'owner')
            ->whereIn('organization_id', app(CustomerMfaPolicy::class)->accessibleOrganizationIds($request))
            ->pluck('organization_id');
        $requests = PortalSiteRequest::whereIn('organization_id', $organizations)
            ->with('organization')->latest()->get();

        return view('aeris::customer.requests', ['requests' => $requests]);
    }

    /**
     * Record a site request with immutable commercial terms and no password.
     *
     * @param  Request  $request  Customer input.
     * @param  int  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse
     */
    public function store(Request $request, int $organization, CustomerAccess $access): RedirectResponse
    {
        $access->membership($request, $organization, true);
        if (app(CustomerSettings::class)->values()['plan_mode'] !== 'request') {
            throw ValidationException::withMessages(['plan' => 'Purchase checkout is not available at the moment.']);
        }
        $data = $request->validate([
            'plan' => ['required', 'integer', 'min:1'], 'period' => ['required', 'in:monthly,yearly'],
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['prohibited'], 'worker_connection_id' => ['prohibited'], 'size' => ['prohibited'],
        ]);
        foreach (['title' => 160, 'admin_user' => 60, 'admin_email' => 254] as $field => $limit) {
            if (strlen($data[$field]) > $limit) {
                throw ValidationException::withMessages([$field => "This field must be at most $limit bytes."]);
            }
        }
        $record = DB::transaction(function () use ($request, $organization, $access, $data): PortalSiteRequest {
            $access->lockOwner($request, $organization);
            $plan = PortalPlan::whereKey($data['plan'])->where('enabled', true)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
            try {
                $snapshot = $plan->snapshot();
            } catch (ValidationException) {
                throw ValidationException::withMessages(['plan' => 'This plan is not available at the moment.']);
            }
            $price = $snapshot[$data['period'].'_price'];
            if ($price === null) {
                throw ValidationException::withMessages(['period' => 'That billing period is not available for this plan.']);
            }
            if (Site::where('slug', $data['slug'])->exists()) {
                throw ValidationException::withMessages(['slug' => 'This site slug is already in use.']);
            }
            $snapshot['period'] = $data['period'];
            $snapshot['price'] = $price;

            return PortalSiteRequest::create(['organization_id' => $organization, 'portal_user_id' => $request->user('customer')->id,
                'portal_plan_id' => $plan->id, 'slug' => $data['slug'], 'title' => $data['title'],
                'admin_user' => $data['admin_user'], 'admin_email' => strtolower($data['admin_email']), 'plan_snapshot' => $snapshot]);
        });
        $recipients = Models::user()::where('role', 'super_admin')->pluck('email')->all();
        try {
            if ($recipients === []) {
                throw new \RuntimeException('No operator email recipients are configured.');
            }
            $url = route('customer-requests.show', $record->id);
            Mail::raw("A customer site request is ready for review:\n\n".$url,
                fn ($message) => $message->to($recipients)->subject('Customer site request'));
            $record->update(['notification_status' => 'sent']);
        } catch (Throwable) {
            Log::warning('Customer site request notification could not be sent.');
            $record->update(['notification_status' => 'failed']);

            return back()->withErrors(['notification' => 'Your request was recorded, but operator notification failed. Contact support.']);
        }

        return back()->with('status', 'Your request was recorded and sent to the operators for review.');
    }
}
