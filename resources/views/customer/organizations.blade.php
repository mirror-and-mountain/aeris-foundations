@extends('aeris::layouts.customer')
@section('title', 'Organizations')
@section('content')
    <h1>@copy('pages.customer-portals.organizations')</h1>
    @if (app(\MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy::class)->requiredForUser(auth('customer')->user()) && ! app(\MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy::class)->hasProof(request()))
        <p class="notice" role="status">@copy('pages.customer-portals.organization-mfa-required') <a href="{{ route('customer.mfa.show') }}">@copy('pages.customer-portals.organization-mfa-setup')</a></p>
    @endif
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">Organization</th><th scope="col">@copy('pages.customer-portals.role')</th><th scope="col">@copy('pages.customer-portals.actions')</th></tr></thead>
        <tbody>
        @forelse ($memberships as $membership)
            <tr><td><a href="{{ route('customer.organizations.show', $membership->organization_id) }}">{{ $membership->organization->name }}</a></td><td>{{ \MM\Aeris\Support\Copy::text('pages.customer-portals.'.match ($membership->role) { 'owner' => 'owner', 'reader' => 'reader', 'site_admin' => 'site-administrator', default => 'role' }) }}</td>
                <td class="py-0 align-middle"><a class="icon-action" href="{{ route('customer.organizations.show', $membership->organization_id) }}" title="Open {{ $membership->organization->name }}" aria-label="Open {{ $membership->organization->name }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a></td></tr>
        @empty
            <tr><td colspan="3">@copy('pages.customer-portals.empty-organizations')</td></tr>
        @endforelse
        </tbody>
    </table></div>
    <form class="card" method="post" action="{{ route('customer.organizations.store') }}">
        @csrf
        <h2>@copy('pages.customer-portals.create-organization')</h2>
        <label for="name">@copy('pages.customer-portals.name')</label><input id="name" name="name" maxlength="100" value="{{ old('name') }}" required>
        <fieldset>
            <legend>@copy('pages.customer-portals.billing-contact')</legend>
            <p class="muted">@copy('pages.customer-portals.create-organization-billing-help')</p>
            <label for="billing_name">@copy('pages.customer-portals.billing-name')</label>
            <input id="billing_name" name="billing_name" maxlength="100" autocomplete="name" value="{{ old('billing_name', auth('customer')->user()->name) }}" required>
            <label for="billing_email">@copy('pages.customer-portals.billing-email')</label>
            <input id="billing_email" name="billing_email" type="email" maxlength="254" autocomplete="email" value="{{ old('billing_email', auth('customer')->user()->email) }}" required>
        </fieldset>
        <button type="submit">@copy('pages.customer-portals.create-organization')</button>
    </form>
@endsection
