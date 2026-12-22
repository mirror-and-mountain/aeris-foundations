@extends('aeris::layouts.customer')
@section('title', 'Billing')
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')">
        <a href="{{ route('customer.organizations.index') }}">@copy('pages.organizations.show.organizations')</a> /
        <a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> /
        <span aria-current="page">@copy('pages.customer-portals.billing')</span>
    </nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::customer.organization.navigation')
    <h2>@copy('pages.customer-portals.billing')</h2>
    @if ($sharedCustomer)<p class="notice warning">@copy('pages.customer-portals.billing-shared-customer')</p>@endif
    @if ($account)
        @unless ($sharedCustomer)<form method="post" action="{{ route('customer.billing.portal', $organization->id) }}">@csrf<button type="submit">Manage subscriptions and payment methods</button></form>@endunless
    @else
        <p>No billing account has been created for this organization.</p>
    @endif
    <h2>@copy('pages.customer-portals.billing-subscriptions')</h2>
    <div class="card table-scroll"><table><thead><tr><th scope="col">@copy('pages.customer-portals.billing-site')</th><th scope="col">@copy('pages.customer-portals.request-plan')</th><th scope="col">@copy('pages.customer-portals.billing-status')</th><th scope="col">@copy('pages.customer-portals.billing-cancellation')</th><th scope="col">@copy('pages.customer-portals.billing-actions')</th></tr></thead><tbody>
        @forelse ($subscriptions as $subscription)
            <tr><td>{{ $subscription['title'] }}</td><td>{{ $subscription['plan'] ?? '—' }}</td><td>{{ str_replace('_', ' ', $subscription['status']) }}</td>
                <td>@if ($subscription['cancellation_requested']) {{ $subscription['cancel_at'] }} @else — @endif</td>
                <td>@if (! $subscription['cancellation_requested'])@if ($subscription['site_id'])<a href="{{ route('customer.billing.plan', [$organization->id, $subscription['request_id']]) }}">@copy('pages.sites.show.plan-details.change')</a> @endif<form method="post" action="{{ route('customer.billing.cancel', [$organization->id, $subscription['request_id']]) }}">@csrf<button type="submit">@copy('pages.customer-portals.billing-cancel-at-period-end')</button></form>@else — @endif</td></tr>
        @empty <tr><td colspan="5">@copy('pages.customer-portals.billing-no-active-subscriptions')</td></tr> @endforelse
    </tbody></table></div>
    <h2>Invoices</h2>
    @if ($error)<p class="notice">{{ $error }}</p>@endif
    @if (! $error)
    <div class="card table-scroll"><table><thead><tr><th scope="col">Invoice</th><th scope="col">@copy('pages.customer-portals.request-plan')</th><th scope="col">Amount due (minor units)</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead><tbody>
        @forelse ($invoices as $invoice)
            <tr><td>@if ($invoice['url'])<a href="{{ $invoice['url'] }}" target="_blank" rel="noopener noreferrer">{{ $invoice['number'] }}</a>@else {{ $invoice['number'] }} @endif</td><td>{{ $invoice['plan'] ?? '—' }}</td><td>{{ $invoice['currency'] }} {{ $invoice['amount_due'] }}</td><td>@if ($invoice['overdue']) @copy('pages.customer-portals.invoices-overdue') @else {{ $invoice['status'] }} @endif</td>
                <td>@if ($invoice['url'])<a class="icon-action" href="{{ $invoice['url'] }}" target="_blank" rel="noopener noreferrer" aria-label="Open invoice {{ $invoice['number'] }}" title="Open invoice {{ $invoice['number'] }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>@else — @endif</td></tr>
        @empty <tr><td colspan="5">No invoices available.</td></tr> @endforelse
    </tbody></table></div>
    @endif
    @include('aeris::customer.organization.orders')
@endsection
