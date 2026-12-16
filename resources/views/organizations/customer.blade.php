@extends('aeris::layouts.app')
@section('title', $membership->user->name)
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.customers.breadcrumb')">
        <a href="{{ route('organizations.index') }}">@copy('pages.organizations.show.organizations')</a> /
        <a href="{{ route('organizations.users', $organization) }}">{{ $organization->name }} — @copy('pages.customer-portals.operator-customers')</a> /
        <span aria-current="page">{{ $membership->user->name }}</span>
    </nav>
    <h1>{{ $membership->user->name }}</h1>
    <section class="card">
        <h2>@copy('pages.customers.account-record')</h2>
        <dl>
            <dt>@copy('pages.customers.name')</dt><dd>{{ $membership->user->name }}</dd>
            <dt>@copy('pages.customers.email')</dt><dd>{{ $membership->user->email }}</dd>
            <dt>@copy('pages.customer-portals.role')</dt>
            <dd>@copy('pages.customer-portals.' . ($membership->role === 'site_admin' ? 'site-administrator' : $membership->role))</dd>
            <dt>@copy('pages.customers.organization')</dt><dd>{{ $organization->name }}</dd>
            @if ($membership->role === 'site_admin')
                <dt>@copy('pages.customer-portals.site-assignments')</dt>
                <dd>{{ $membership->sites->pluck('title')->join(', ') ?: '—' }}</dd>
            @endif
        </dl>
        @if (auth('web')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
            <p><a href="{{ route('management.customers.edit', $membership->user->id) }}">@copy('pages.customers.edit-account')</a></p>
        @endif
    </section>
@endsection
