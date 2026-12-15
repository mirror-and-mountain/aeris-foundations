@extends('aeris::layouts.customer')
@section('title', 'Billing')
@section('content')
    <nav aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('customer.organizations.index') }}">@copy('pages.organizations.show.organizations')</a> / <span aria-current="page">{{ $organization->name }}</span></nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::customer.organization.navigation')
    <h2>@copy('pages.customer-portals.billing')</h2>
    @if ($sharedCustomer)<p class="notice warning">@copy('pages.customer-portals.billing-shared-customer')</p>@endif
    @if ($account)
        @unless ($sharedCustomer)<form method="post" action="{{ route('customer.billing.portal', $organization->id) }}">@csrf<button type="submit">Manage subscriptions and payment methods</button></form>@endunless
    @else
        <p>No billing account has been created for this organization.</p>
    @endif
    <form class="card" id="billing-contact" method="post" action="{{ route('customer.billing.contact.update', $organization->id) }}">
        @csrf @method('PUT')
        <h2>@copy('pages.customer-portals.billing-contact')</h2>
        <p class="muted">@copy('pages.customer-portals.billing-contact-help')</p>
        @if ($billingContactPending)<p class="notice warning">@copy('pages.customer-portals.billing-contact-pending')</p>@endif
        <div class="form-grid items-start">
            @foreach ([
                'billing_name' => ['billing-name', 'text', 100, 'name', true],
                'billing_email' => ['billing-email', 'email', 254, 'email', true],
                'billing_address_line1' => ['billing-address-line1', 'text', 200, 'address-line1', false],
                'billing_address_line2' => ['billing-address-line2', 'text', 200, 'address-line2', false],
                'billing_city' => ['billing-city', 'text', 100, 'address-level2', false],
                'billing_state' => ['billing-state', 'text', 100, 'address-level1', false],
                'billing_postal_code' => ['billing-postal-code', 'text', 20, 'postal-code', false],
                'billing_country' => ['billing-country', 'text', 2, 'country', false],
            ] as $field => [$label, $type, $max, $autocomplete, $required])
                <div>
                    <label for="{{ $field }}">{{ \MM\Aeris\Support\Copy::text('pages.customer-portals.'.$label) }}</label>
                    <input id="{{ $field }}" name="{{ $field }}" type="{{ $type }}" maxlength="{{ $max }}" autocomplete="{{ $autocomplete }}"
                        value="{{ old($field, $organization->{$field}) }}" @required($required)
                        @if ($field === 'billing_country') aria-describedby="billing-country-help" @endif>
                    @if ($field === 'billing_country')<p class="muted" id="billing-country-help">@copy('pages.customer-portals.billing-country-help')</p>@endif
                    @error($field)<p class="error" role="alert">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>
        <button type="submit">@copy('pages.customer-portals.billing-contact-save')</button>
    </form>
    <h2>@copy('pages.customer-portals.billing-subscriptions')</h2>
    <div class="card table-scroll"><table><thead><tr><th scope="col">@copy('pages.customer-portals.billing-site')</th><th scope="col">@copy('pages.customer-portals.request-plan')</th><th scope="col">@copy('pages.customer-portals.billing-status')</th><th scope="col">@copy('pages.customer-portals.billing-cancellation')</th><th scope="col">@copy('pages.customer-portals.billing-actions')</th></tr></thead><tbody>
        @forelse ($subscriptions as $subscription)
            <tr><td>{{ $subscription['title'] }}</td><td>{{ $subscription['plan'] ?? '—' }}</td><td>{{ str_replace('_', ' ', $subscription['status']) }}</td>
                <td>@if ($subscription['cancellation_requested']) {{ $subscription['cancel_at'] }} @else — @endif</td>
                <td>@if (! $subscription['cancellation_requested'])<form method="post" action="{{ route('customer.billing.cancel', [$organization->id, $subscription['request_id']]) }}">@csrf<button type="submit">@copy('pages.customer-portals.billing-cancel-at-period-end')</button></form>@else — @endif</td></tr>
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
@endsection
