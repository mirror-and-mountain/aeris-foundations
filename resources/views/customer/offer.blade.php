@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.offer.title'))
@section('content')
    @php($plan = $offer->plan)
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')">
        <a href="{{ route('customer.organizations.index') }}">@copy('pages.organizations.show.organizations')</a> /
        <a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> /
        <a href="{{ route('customer.billing.show', $organization->id) }}#orders">@copy('pages.customer-portals.back-orders')</a> /
        <span aria-current="page">@copy('pages.customer-portals.offer.title')</span>
    </nav>
    <h1>@copy('pages.customer-portals.offer.title')</h1>
    <p class="text-fg-muted">@copy('pages.customer-portals.offer.description', ['organization' => $organization->name])</p>
    @if ($offer->state !== 'open')
        <p class="notice">@copy('pages.customer-portals.offer.states.'.$offer->state)</p>
    @elseif (! $plan->enabled || $plan->archived_at)
        <p class="notice warning">@copy('pages.customer-portals.offer.plan-unavailable')</p>
    @elseif (! $payable)
        <p class="notice warning">@copy('pages.customer-portals.offer-unpayable')</p>
    @endif
    @php($choice = $plan->choice($environmentSizes))
    <div class="card" x-data="customerPlanForm(@js([$choice]), @js($plan->id), @js($offer->period), '', '', @js($offer->details['location'] ?? ''), @js($offer->details['application'] ?? ''))" x-init="choosePlan()">
        <div class="grid gap-6 lg:grid-cols-2">
            <div>
                <dl>
                    <dt>@copy('pages.customer-portals.request-site-title')</dt><dd>{{ $offer->details['title'] ?? '' }}</dd>
                    <dt>@copy('pages.customer-portals.request-site-slug')</dt><dd>{{ $offer->details['slug'] ?? '' }}</dd>
                    <dt>@copy('pages.customer-portals.request-plan')</dt><dd>{{ $plan->name }}</dd>
                    <dt>@copy('pages.customer-portals.request-period')</dt><dd>@copy('pages.customer-portals.request-'.$offer->period)</dd>
                    <dt>@copy('pages.customer-portals.payment-method')</dt><dd>@copy('pages.customer-portals.payment-methods.subscription')</dd>
                </dl>
                @if ($offer->state === 'open' && $plan->enabled && ! $plan->archived_at && $payable)
                    <p>@copy('pages.customer-portals.offer.accept-help')</p>
                    <form method="post" action="{{ route('customer.offers.accept', [$organization->id, $offer->id]) }}">
                        @csrf
                        @unless (isset($offer->details['application']))
                            @include('aeris::customer.partials.application-select')
                        @endunless
                        @unless (isset($offer->details['location']))
                            @include('aeris::customer.partials.location-select')
                        @endunless
                        <button type="submit">@copy('pages.customer-portals.continue-checkout')</button>
                    </form>
                @elseif ($offer->state === 'accepted')
                    <a class="button" href="{{ route('customer.billing.show', $organization->id) }}#orders">@copy('pages.customer-portals.back-orders')</a>
                @endif
            </div>
            @include('aeris::customer.partials.plan-summary')
        </div>
    </div>
@endsection
