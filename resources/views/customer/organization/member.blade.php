@extends('aeris::layouts.customer')
@section('title', $member->user->name)
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.customers.breadcrumb')">
        <a href="{{ route('customer.organizations.index') }}">@copy('pages.organizations.show.organizations')</a> /
        <a href="{{ route('customer.organizations.users', $organization->id) }}">{{ $organization->name }} — @copy('pages.customer-portals.operator-users-tab')</a> /
        <span aria-current="page">{{ $member->user->name }}</span>
    </nav>
    <h1>{{ $member->user->name }}</h1>
    <section class="card">
        <h2>@copy('pages.customers.account-record')</h2>
        <dl>
            <dt>@copy('pages.customers.name')</dt><dd>{{ $member->user->name }}</dd>
            <dt>@copy('pages.customers.email')</dt><dd>{{ $member->user->email }}</dd>
            <dt>@copy('pages.customer-portals.role')</dt>
            <dd>@copy('pages.customer-portals.' . ($member->role === 'site_admin' ? 'site-administrator' : $member->role))</dd>
            <dt>@copy('pages.customers.organization')</dt><dd>{{ $organization->name }}</dd>
            @if (app(\MM\Aeris\Integrations\Umami\Services\Umami::class)->configured())
                <dt>@copy('pages.customer-portals.analytics-access')</dt>
                <dd>@copy('pages.customer-portals.analytics-access-levels.'.app(\MM\Aeris\Analytics\Services\AnalyticsAccess::class)->customerLevel($member))</dd>
            @endif
            @if ($member->role === 'site_admin')
                <dt>@copy('pages.customer-portals.site-assignments')</dt>
                <dd>{{ $member->sites->pluck('title')->join(', ') ?: '—' }}</dd>
            @endif
        </dl>
    </section>
@endsection
