<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use MM\Aeris\CustomerPortal\Services\ServiceSubscriptionSync;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\CustomerPortal\Services\StripeLog;
use MM\Aeris\CustomerPortal\Services\StripeRequestFailed;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Throwable;

class OperatorSubscriptionController extends Controller
{
    public const BILLING_STATUSES = ['not_configured', 'setup_pending', 'setup_uncertain', 'setup_failed', 'active',
        'payment_issue', 'cancelled', 'deleted'];

    /**
     * List service subscriptions across every organization with search and billing filters.
     *
     * @param  Request  $request  Authenticated operator with optional filters.
     * @param  Stripe  $stripe  Stripe configuration, used to choose dashboard links for the active realm.
     * @return View
     */
    public function index(Request $request, Stripe $stripe): View
    {
        $serviceTypes = app(Features::class)->serviceTypes();
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::BILLING_STATUSES)],
            'payment_method' => ['nullable', Rule::in(ServiceSubscription::PAYMENT_METHODS)],
            'service_type' => ['nullable', Rule::in(array_keys($serviceTypes))],
            'plan' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = ServiceSubscription::query()->with(['organization', 'plan', 'subject']);
        if (($filters['status'] ?? null) !== null) {
            $query->where('billing_status', $filters['status']);
        } else {
            $query->where(fn (Builder $query) => $query->where('billing_status', '!=', 'not_configured')
                ->orWhereNotNull('stripe_subscription_id')->orWhere('payment_method', 'complimentary'));
        }
        foreach (['payment_method' => 'payment_method', 'service_type' => 'service_type', 'plan' => 'portal_plan_id'] as $filter => $column) {
            if (($filters[$filter] ?? null) !== null) {
                $query->where($column, $filters[$filter]);
            }
        }
        if (filled($filters['q'] ?? null)) {
            $search = '%'.$filters['q'].'%';
            $query->where(fn (Builder $query) => $query->where('title', 'like', $search)
                ->orWhere('stripe_subscription_id', 'like', $search)
                ->orWhereHas('organization', fn (Builder $organization) => $organization->where('name', 'like', $search))
                ->orWhereHas('plan', fn (Builder $plan) => $plan->where('name', 'like', $search))
                ->orWhereHasMorph('subject', [PortalSiteRequest::class], fn (Builder $order) => $order->where('slug', 'like', $search)
                    ->orWhereHas('site', fn (Builder $site) => $site->where('title', 'like', $search)->orWhere('slug', 'like', $search))));
        }

        $subscriptions = $query->latest('id')->paginate(25)->withQueryString();
        $subscriptions->getCollection()->loadMorph('subject', [PortalSiteRequest::class => ['purchase']]);

        return view('aeris::customer.operator-subscriptions', [
            'subscriptions' => $subscriptions,
            'filters' => $filters + ['q' => null, 'status' => null, 'payment_method' => null, 'service_type' => null, 'plan' => null],
            'statuses' => self::BILLING_STATUSES,
            'paymentMethods' => ServiceSubscription::PAYMENT_METHODS,
            'serviceTypes' => $serviceTypes,
            'plans' => PortalPlan::orderBy('name')->orderBy('id')->get(['id', 'name', 'archived_at']),
            'stripeLive' => $this->stripeLive($stripe),
        ]);
    }

    /**
     * Report whether saved Stripe credentials target live mode, so dashboard links open the right realm.
     *
     * @param  Stripe  $stripe  Stripe configuration.
     * @return bool
     */
    private function stripeLive(Stripe $stripe): bool
    {
        try {
            return str_starts_with($stripe->credentials(false)['secret_key'], 'sk_live_');
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Refresh one subscription's status, period and cancellation dates from Stripe.
     *
     * @param  Request  $request  Authenticated super administrator.
     * @param  int  $subscription  Service subscription identifier.
     * @param  ServiceSubscriptionSync  $sync  Shared Stripe state handler.
     * @return RedirectResponse
     */
    public function sync(Request $request, int $subscription, ServiceSubscriptionSync $sync): RedirectResponse
    {
        abort_unless($request->user('web')?->role === PortalRole::SuperAdmin, 403);
        $record = ServiceSubscription::findOrFail($subscription);
        abort_if($record->isComplimentary() || $record->stripe_subscription_id === null, 409);
        try {
            $sync->sync($record);
        } catch (Throwable $exception) {
            StripeLog::syncFailed($record->stripe_subscription_id,
                $exception instanceof StripeRequestFailed ? $exception->summary() : $exception->getMessage());
            report($exception);

            return back()->withErrors(['sync' => Copy::text('pages.customer-portals.subscriptions-sync-failed')]);
        }

        return back()->with('status', Copy::text('pages.customer-portals.subscriptions-synced', ['title' => $record->title]));
    }
}
