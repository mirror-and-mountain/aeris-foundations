@extends('aeris::layouts.customer')
@section('title', 'Billing')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> / Billing</nav>
    <h1>Billing</h1>
    @if ($account)
        <form method="post" action="{{ route('customer.billing.portal', $organization->id) }}">@csrf<button type="submit">Manage subscriptions and payment methods</button></form>
    @else
        <p>No billing account has been created for this organization.</p>
    @endif
    <h2>Invoices</h2>
    @if ($error)<p class="notice">{{ $error }}</p>@endif
    @if (! $error)
    <div class="card table-scroll"><table><thead><tr><th scope="col">Invoice</th><th scope="col">Amount due (minor units)</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead><tbody>
        @forelse ($invoices as $invoice)
            <tr><td>{{ $invoice['number'] }}</td><td>{{ $invoice['currency'] }} {{ $invoice['amount_due'] }}</td><td>{{ $invoice['status'] }}</td>
                <td>@if ($invoice['url'])<a class="icon-action" href="{{ $invoice['url'] }}" target="_blank" rel="noopener noreferrer" aria-label="Open invoice {{ $invoice['number'] }}" title="Open invoice {{ $invoice['number'] }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>@else — @endif</td></tr>
        @empty <tr><td colspan="4">No invoices available.</td></tr> @endforelse
    </tbody></table></div>
    @endif
@endsection
