@extends('aeris::layouts.app')
@section('title', $serviceType->plansTitle)
@section('content')
    @include('aeris::customer.partials.plan-navigation')
    <h2>{{ $serviceType->plansTitle }}</h2>
    <p>@copy('pages.services.plans.intro')</p>
    <p>@copy('pages.customer-portals.plan-stripe-intro')</p>
    <p class="muted">@copy('pages.services.plans.delete-help')</p>
    @if ($stripeAvailable)
        <p><a class="button" href="{{ route('customer-plans.create', $serviceType->id) }}">@copy('pages.services.plans.create', ['plan' => $serviceType->planTitle])</a></p>
        @if ($plans->contains(fn ($plan) => ! $plan->archived_at && ! $catalog->linked($plan)))
            <p class="notice">@copy('pages.customer-portals.plan-stripe-unlinked-note')</p>
        @endif
    @else
        <p class="notice">@copy('pages.customer-portals.plan-stripe-unavailable')</p>
    @endif
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">@copy('pages.services.plans.heading-plan')</th><th scope="col">@copy('pages.services.plans.heading-includes')</th><th scope="col">@copy('pages.services.plans.heading-prices')</th><th scope="col">@copy('pages.services.plans.heading-status')</th><th scope="col">@copy('pages.customer-portals.plan-stripe-heading')</th><th scope="col">@copy('pages.services.plans.heading-actions')</th></tr></thead>
        <tbody>
        @forelse ($plans as $plan)
            <tr>
                <td><a href="{{ route('customer-plans.edit', $plan->id) }}">{{ $plan->name }}</a></td>
                <td>@foreach (($serviceType->summary)($plan) as $line) <div>{{ $line }}</div> @endforeach</td>
                <td>{{ $plan->currency }} @if ($plan->monthly_price !== null) @copy('pages.services.plans.per-month', ['amount' => $plan->monthly_price]) @endif @if ($plan->yearly_price !== null) @copy('pages.services.plans.per-year', ['amount' => $plan->yearly_price]) @endif</td>
                <td>@copy($plan->archived_at ? 'pages.services.plans.status-archived' : ($plan->enabled ? 'pages.services.plans.status-enabled' : 'pages.services.plans.status-disabled'))
                    @if ($plan->service_type === \MM\Aeris\CustomerPortal\ServiceTypes\WordPressHosting::ID)
                        @if (! $plan->fitsMachine())<p class="notice">@copy('pages.provider-sizes.plan-inactive')</p>@endif
                        @if ($unserved = $plan->unservedLocations())<p class="notice">@copy('pages.provider-sizes.plan-unserved', ['locations' => implode(', ', $unserved)])</p>@endif
                    @endif
                    @if ($plan->currency !== $instanceCurrency)<p class="notice">@copy('pages.instance-currency.plan-unavailable')</p>@endif
                </td>
                <td>
                    @if ($catalog->linked($plan))
                        <span class="status status-ready">@copy('pages.customer-portals.plan-stripe-linked')</span> <code>{{ $plan->stripe_product_id }}</code>
                    @elseif ($plan->stripe_product_id)
                        <span class="status status-unlinked">@copy('pages.customer-portals.plan-stripe-other-mode')</span>
                    @else
                        <span class="status status-unlinked">@copy('pages.customer-portals.plan-stripe-unlinked')</span>
                    @endif
                </td>
                <td><div class="action-bar">
                    @if (! $plan->archived_at && $stripeAvailable)
                        <form method="post" action="{{ route('customer-plans.stripe', $plan->id) }}">@csrf<x-aeris::icon-action type="submit" icon="refresh" :label="\MM\Aeris\Support\Copy::text($catalog->linked($plan) ? 'pages.customer-portals.plan-stripe-relink' : 'pages.customer-portals.plan-stripe-link').': '.$plan->name" /></form>
                    @endif
                    @unless ($plan->archived_at)
                        <form method="post" action="{{ route('customer-plans.archive', $plan->id) }}">@csrf<x-aeris::icon-action type="submit" icon="archive" :label="\MM\Aeris\Support\Copy::text('pages.services.plans.archive-label', ['name' => $plan->name])" /></form>
                    @endunless
                    @if (! $plan->subscriptions_exists && ! $plan->orders_exists && ! $plan->offers_exists)
                        <form method="post" action="{{ route('customer-plans.destroy', $plan->id) }}">@csrf @method('DELETE')<x-aeris::icon-action type="submit" icon="delete" :danger="true" :label="\MM\Aeris\Support\Copy::text('pages.services.plans.delete-label', ['name' => $plan->name])" /></form>
                    @endif
                </div></td>
            </tr>
        @empty
            <tr><td colspan="6">@copy('pages.services.plans.empty', ['plans' => $serviceType->plansTitle])</td></tr>
        @endforelse
        </tbody>
    </table></div>
@endsection
