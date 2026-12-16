@extends('aeris::layouts.customer')
@section('title', 'Organizations')
@section('content')
    <h1>@copy('pages.customer-portals.organizations')</h1>
    @if (app(\MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy::class)->requiredForUser(auth('customer')->user()) && ! app(\MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy::class)->hasProof(request()))
        <p class="notice" role="status">@copy('pages.customer-portals.organization-mfa-required') <a href="{{ route('customer.mfa.show') }}">@copy('pages.customer-portals.organization-mfa-setup')</a></p>
    @endif
    <p><a class="button" href="{{ route('customer.organizations.create') }}" wire:navigate>@copy('pages.customer-portals.create-organization')</a></p>
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">Organization</th><th scope="col">@copy('pages.customer-portals.role')</th><th scope="col">@copy('pages.customer-portals.actions')</th></tr></thead>
        <tbody>
        @forelse ($memberships as $membership)
            <tr><td><a href="{{ route('customer.organizations.show', $membership->organization_id) }}">{{ $membership->organization->name }}</a></td><td>{{ \MM\Aeris\Support\Copy::text('pages.customer-portals.'.match ($membership->role) { 'owner' => 'owner', 'reader' => 'reader', 'site_admin' => 'site-administrator', default => 'role' }) }}</td>
                <td><a href="{{ route('customer.organizations.show', $membership->organization_id) }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.organizations.manager.manage-organization-label', ['organization' => $membership->organization->name]) }}">@copy('pages.organizations.manager.manage-organization')</a></td></tr>
        @empty
            <tr><td colspan="3">@copy('pages.customer-portals.empty-organizations')</td></tr>
        @endforelse
        </tbody>
    </table></div>
@endsection
