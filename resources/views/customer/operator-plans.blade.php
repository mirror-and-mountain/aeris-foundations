@extends('aeris::layouts.app')
@section('title', $serviceType->plansTitle)
@section('content')
    @include('aeris::customer.partials.plan-navigation')
    <h2>{{ $serviceType->plansTitle }}</h2>
    <p>@copy('pages.services.plans.intro')</p>
    <p>@copy('pages.customer-portals.plan-stripe-intro')</p>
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
                <td>@copy($plan->archived_at ? 'pages.services.plans.status-archived' : ($plan->enabled ? 'pages.services.plans.status-enabled' : 'pages.services.plans.status-disabled'))</td>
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
                        <form method="post" action="{{ route('customer-plans.stripe', $plan->id) }}">@csrf<button class="button secondary" type="submit">@copy($catalog->linked($plan) ? 'pages.customer-portals.plan-stripe-relink' : 'pages.customer-portals.plan-stripe-link')</button></form>
                    @endif
                    @unless ($plan->archived_at)
                        <a class="icon-action" href="{{ route('customer-plans.edit', $plan->id) }}" title="@copy('pages.services.plans.edit-label', ['name' => $plan->name])" aria-label="@copy('pages.services.plans.edit-label', ['name' => $plan->name])"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a>
                        <form method="post" action="{{ route('customer-plans.archive', $plan->id) }}">@csrf<button class="icon-action danger" type="submit" title="@copy('pages.services.plans.archive-label', ['name' => $plan->name])" aria-label="@copy('pages.services.plans.archive-label', ['name' => $plan->name])"><svg class="action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></button></form>
                    @endunless
                </div></td>
            </tr>
        @empty
            <tr><td colspan="6">@copy('pages.services.plans.empty', ['plans' => $serviceType->plansTitle])</td></tr>
        @endforelse
        </tbody>
    </table></div>
@endsection
