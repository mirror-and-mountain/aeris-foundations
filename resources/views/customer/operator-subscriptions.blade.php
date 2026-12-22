@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.subscriptions'))
@section('content')
    <h1>@copy('pages.customer-portals.subscriptions')</h1>
    <p class="mb-5 text-fg-muted">@copy('pages.customer-portals.subscriptions-description')</p>
    @include('aeris::customer.partials.provision-buttons')
    <form method="get" class="card filter-bar">
        <div>
            <label for="subscription-search">@copy('pages.customer-portals.subscriptions-search')</label>
            <input id="subscription-search" type="search" name="q" maxlength="100" value="{{ $filters['q'] }}">
        </div>
        <div>
            <label for="subscription-status">@copy('pages.customer-portals.subscriptions-billing-status')</label>
            <select id="subscription-status" name="status">
                <option value="">@copy('pages.customer-portals.subscriptions-all')</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status }}" @selected($filters['status'] === $status)>@copy('pages.customer-portals.subscriptions-statuses.'.$status)</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="subscription-payment-method">@copy('pages.customer-portals.payment-method')</label>
            <select id="subscription-payment-method" name="payment_method">
                <option value="">@copy('pages.customer-portals.subscriptions-all')</option>
                @foreach ($paymentMethods as $method)
                    <option value="{{ $method }}" @selected($filters['payment_method'] === $method)>@copy('pages.customer-portals.payment-methods.'.$method)</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="subscription-service-type">@copy('pages.customer-portals.subscriptions-service-type')</label>
            <select id="subscription-service-type" name="service_type">
                <option value="">@copy('pages.customer-portals.subscriptions-all')</option>
                @foreach ($serviceTypes as $id => $serviceType)
                    <option value="{{ $id }}" @selected($filters['service_type'] === $id)>{{ $serviceType->title }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="subscription-plan">@copy('pages.customer-portals.request-plan')</label>
            <select id="subscription-plan" name="plan">
                <option value="">@copy('pages.customer-portals.subscriptions-all')</option>
                @foreach ($plans as $plan)
                    <option value="{{ $plan->id }}" @selected((int) $filters['plan'] === $plan->id)>{{ $plan->name }}@if ($plan->archived_at) (@copy('pages.customer-portals.subscriptions-plan-archived'))@endif</option>
                @endforeach
            </select>
        </div>
        <button class="button" type="submit">@copy('pages.customer-portals.subscriptions-filter')</button>
    </form>
    <div class="card table-scroll">
        <table>
            <thead><tr>
                <th scope="col">@copy('pages.customer-portals.request-organization')</th>
                <th scope="col">@copy('pages.customer-portals.site')</th>
                <th scope="col">@copy('pages.customer-portals.request-plan')</th>
                <th scope="col">@copy('pages.customer-portals.subscriptions-service-type')</th>
                <th scope="col">@copy('pages.customer-portals.payment-method')</th>
                <th scope="col">@copy('pages.customer-portals.subscriptions-billing-status')</th>
                <th scope="col">@copy('pages.customer-portals.subscriptions-dates')</th>
                <th scope="col">@copy('pages.customer-portals.subscriptions-stripe')</th>
                <th scope="col">@copy('pages.customer-portals.actions')</th>
            </tr></thead>
            <tbody>
                @forelse ($subscriptions as $subscription)
                    @php($order = $subscription->subject instanceof \MM\Aeris\CustomerPortal\Models\PortalSiteRequest ? $subscription->subject : null)
                    <tr>
                        <td><a href="{{ route('organizations.show', $subscription->organization_id) }}">{{ $subscription->organization?->name }}</a></td>
                        <td>@if ($order?->site_id)<a href="{{ route('organizations.sites.show', [$subscription->organization_id, $order->site_id]) }}">{{ $subscription->title }}</a>@else {{ $subscription->title }} @endif</td>
                        <td>@include('aeris::customer.partials.subscription-plan', ['plan' => $subscription->plan, 'link' => true])</td>
                        <td>{{ isset($serviceTypes[$subscription->service_type]) ? $serviceTypes[$subscription->service_type]->title : $subscription->service_type }}</td>
                        <td>@copy('pages.customer-portals.payment-methods.'.$subscription->payment_method)</td>
                        <td><span class="status">@copy('pages.customer-portals.subscriptions-statuses.'.$subscription->billing_status)</span></td>
                        <td>
                            @if ($subscription->cancellation_effective_at)
                                @copy('pages.customer-portals.subscriptions-ends', ['date' => $subscription->cancellation_effective_at->toFormattedDateString()])
                            @elseif ($subscription->cancellation_requested_at)
                                @copy('pages.customer-portals.subscriptions-cancellation-requested')
                            @elseif ($subscription->billing_period_end)
                                @copy('pages.customer-portals.subscriptions-renews', ['date' => $subscription->billing_period_end->toFormattedDateString()])
                            @else — @endif
                            @if ($subscription->stripe_synced_at)<br><small class="text-fg-muted">@copy('pages.customer-portals.subscriptions-synced-at', ['time' => $subscription->stripe_synced_at->diffForHumans()])</small>@endif
                        </td>
                        <td>@if ($url = $subscription->stripeDashboardUrl($stripeLive))<a href="{{ $url }}" target="_blank" rel="noopener noreferrer" aria-label="@copy('pages.customer-portals.subscriptions-open-stripe', ['id' => $subscription->stripe_subscription_id])"><code>{{ $subscription->stripe_subscription_id }}</code></a>@else — @endif</td>
                        <td>
                            @if (! $subscription->isComplimentary() && $subscription->stripe_subscription_id)
                                <form method="post" action="{{ route('customer-subscriptions.sync', $subscription->id) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                                    @csrf
                                    <button type="submit" class="button" :disabled="busy" aria-label="@copy('pages.customer-portals.subscriptions-sync-label', ['title' => $subscription->title])">@copy('pages.customer-portals.subscriptions-sync')</button>
                                </form>
                            @endif
                            @if ($order?->site_id && ! $subscription->cancellation_requested_at)
                                <a href="{{ route('customer-subscriptions.plan', $subscription->id) }}">@copy('pages.sites.show.plan-details.change')</a>
                            @endif
                            @if ($order && ($purchase = $order->purchase))
                                <a href="{{ route('customer-orders.show', $purchase->id) }}">@copy('pages.customer-portals.order-review')</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9">@copy('pages.customer-portals.subscriptions-empty')</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($subscriptions->hasPages())
        <nav aria-label="@copy('pages.customer-portals.subscriptions-pages')">
            @if ($subscriptions->previousPageUrl()) <a href="{{ $subscriptions->previousPageUrl() }}">@copy('pages.organizations.directory.previous')</a> @endif
            <span>@copy('pages.organizations.directory.page') {{ $subscriptions->currentPage() }} @copy('pages.organizations.directory.of') {{ $subscriptions->lastPage() }}</span>
            @if ($subscriptions->nextPageUrl()) <a href="{{ $subscriptions->nextPageUrl() }}">@copy('pages.organizations.directory.next')</a> @endif
        </nav>
    @endif
@endsection
