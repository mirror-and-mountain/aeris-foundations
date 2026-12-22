<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerPlanChanges;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;

class PlanChangeController extends Controller
{
    /**
     * Show the plans an operator can move a subscribed site to.
     *
     * @param  int  $subscription  Service subscription identifier.
     * @param  CustomerPlanChanges  $changes  Plan change service.
     * @return View
     */
    public function operatorShow(int $subscription, CustomerPlanChanges $changes): View
    {
        $order = $this->operatorOrder($subscription);

        return $this->page($order, $changes, 'aeris::layouts.app', route('customer-subscriptions.plan.store', $subscription),
            route('organizations.sites.show', [$order->organization_id, $order->site_id]));
    }

    /**
     * Start an operator plan change.
     *
     * @param  Request  $request  Selected plan.
     * @param  int  $subscription  Service subscription identifier.
     * @param  CustomerPlanChanges  $changes  Plan change service.
     * @return RedirectResponse
     */
    public function operatorStore(Request $request, int $subscription, CustomerPlanChanges $changes): RedirectResponse
    {
        $order = $this->operatorOrder($subscription);

        return $this->start($request, $order, $changes, 'operator', (string) $request->user()?->getAuthIdentifier());
    }

    /**
     * Show the plans an organization owner can move their site to.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  string  $organization  Organization identifier.
     * @param  int  $siteRequest  Site order identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerPlanChanges  $changes  Plan change service.
     * @return View
     */
    public function customerShow(Request $request, string $organization, int $siteRequest, CustomerAccess $access, CustomerPlanChanges $changes): View
    {
        $access->membership($request, $organization, true);
        $order = PortalSiteRequest::where('organization_id', $organization)->whereNotNull('site_id')->findOrFail($siteRequest);

        return $this->page($order, $changes, 'aeris::layouts.customer',
            route('customer.billing.plan.store', [$organization, $order->id]),
            route('customer.sites.show', [$organization, $order->site_id]));
    }

    /**
     * Start a customer plan change.
     *
     * @param  Request  $request  Authenticated owner and selected plan.
     * @param  string  $organization  Organization identifier.
     * @param  int  $siteRequest  Site order identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerPlanChanges  $changes  Plan change service.
     * @return RedirectResponse
     */
    public function customerStore(Request $request, string $organization, int $siteRequest, CustomerAccess $access, CustomerPlanChanges $changes): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $order = PortalSiteRequest::where('organization_id', $organization)->whereNotNull('site_id')->findOrFail($siteRequest);

        return $this->start($request, $order, $changes, 'customer', (string) $request->user('customer')->id);
    }

    /**
     * Resolve the site order a subscription bills for.
     *
     * @param  int  $subscription  Service subscription identifier.
     * @return PortalSiteRequest
     */
    private function operatorOrder(int $subscription): PortalSiteRequest
    {
        $record = ServiceSubscription::findOrFail($subscription);
        abort_unless($record->subject instanceof PortalSiteRequest && $record->subject->site_id !== null, 404);

        return $record->subject;
    }

    /**
     * Render the shared plan change page.
     *
     * @param  PortalSiteRequest  $order  Site order.
     * @param  CustomerPlanChanges  $changes  Plan change service.
     * @param  string  $layout  Operator or customer layout.
     * @param  string  $action  Form target.
     * @param  string  $back  Site page.
     * @return View
     */
    private function page(PortalSiteRequest $order, CustomerPlanChanges $changes, string $layout, string $action, string $back): View
    {
        $order->load('site.environments', 'site.rootEnvironment', 'subscription', 'plan');

        return view('aeris::customer.plan-change', ['layout' => $layout, 'order' => $order, 'action' => $action, 'back' => $back,
            'options' => $changes->options($order), 'blocker' => $changes->blocker($order), 'latest' => $changes->latest($order)]);
    }

    /**
     * Validate the chosen plan and start the change.
     *
     * @param  Request  $request  Selected plan.
     * @param  PortalSiteRequest  $order  Site order.
     * @param  CustomerPlanChanges  $changes  Plan change service.
     * @param  string  $by  Either operator or customer.
     * @param  string|null  $byId  Requesting user.
     * @return RedirectResponse
     */
    private function start(Request $request, PortalSiteRequest $order, CustomerPlanChanges $changes, string $by, ?string $byId): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', 'integer', 'min:1'], 'location' => ['nullable', 'integer', 'min:1'],
            'confirm' => ['accepted']]);
        try {
            $changes->request($order, (int) $data['plan'], isset($data['location']) ? (int) $data['location'] : null, $by, $byId);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return back()->with('status', Copy::text('messages.plan-changes.started'));
    }
}
