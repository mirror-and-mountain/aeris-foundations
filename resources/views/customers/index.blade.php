@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.customers.title'))
@section('content')
    <h1>@copy('pages.customers.title')</h1>
    <p>@copy('pages.customers.description')</p>
    <form method="get" class="card filter-bar">
        <div>
            <label for="customer-search">@copy('pages.customers.search')</label>
            <input id="customer-search" name="q" type="search" maxlength="100" value="{{ request('q') }}">
        </div>
        <button type="submit">@copy('pages.customers.filter')</button>
    </form>
    <div class="card table-scroll">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">@copy('pages.customers.name')</th>
                    <th scope="col">@copy('pages.customers.email')</th>
                    <th scope="col">@copy('pages.customers.organizations')</th>
                    <th scope="col">@copy('pages.customers.email-verified')</th>
                    <th scope="col">@copy('pages.customers.actions')</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($customers as $customer)
                    <tr>
                        <td><a href="{{ route('management.customers.edit', $customer->id) }}">{{ $customer->name }}</a></td>
                        <td>{{ $customer->email }}</td>
                        <td>
                            @forelse ($customer->memberships as $membership)
                                <div>{{ $membership->organization?->name ?? $membership->organization_id }} — @copy('pages.customer-portals.' . ($membership->role === 'site_admin' ? 'site-administrator' : $membership->role))</div>
                            @empty
                                @copy('pages.customers.no-organizations')
                            @endforelse
                        </td>
                        <td>@copy($customer->email_verified_at ? 'pages.customers.yes' : 'pages.customers.no')</td>
                        <td>
                            <a class="icon-action" href="{{ route('management.customers.edit', $customer->id) }}"
                                title="@copy('pages.customers.manage-customer', ['name' => $customer->name])"
                                aria-label="@copy('pages.customers.manage-customer', ['name' => $customer->name])">
                                <svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg>
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">@copy('pages.customers.empty')</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($customers->hasPages())
        <nav aria-label="@copy('pages.customers.pagination')">
            @if ($customers->previousPageUrl()) <a href="{{ $customers->previousPageUrl() }}">@copy('pages.customers.previous')</a> @endif
            <span>@copy('pages.customers.page') {{ $customers->currentPage() }} @copy('pages.customers.of') {{ $customers->lastPage() }}</span>
            @if ($customers->nextPageUrl()) <a href="{{ $customers->nextPageUrl() }}">@copy('pages.customers.next')</a> @endif
        </nav>
    @endif
@endsection
