@php($planMode = $mode ?? app(\MM\Aeris\CustomerPortal\Services\CustomerSettings::class)->values()['plan_mode'])
<nav class="section-nav" aria-label="@copy('pages.organizations.show.organization-sections')">
    <a href="{{ route('customer.organizations.show', $organization->id) }}" @if (request()->routeIs('customer.organizations.show', 'customer.legacy.organizations.show')) aria-current="page" @endif>@copy('pages.organizations.show.services')</a>
    @if (in_array($membership->role, ['owner', 'site_admin'], true))
        <a href="{{ route('customer.alerts.show', $organization->id) }}" @if (request()->routeIs('customer.alerts.show', 'customer.legacy.alerts.show')) aria-current="page" @endif>@copy('pages.alerts.title')</a>
    @endif
    @if ($membership->role === 'owner')
        @if ($planMode === 'request')
            <a href="{{ route('customer.organizations.requests', $organization->id) }}" @if (request()->routeIs('customer.organizations.requests', 'customer.legacy.organizations.requests', 'customer.requests.create', 'customer.legacy.requests.create')) aria-current="page" @endif>@copy('pages.customer-portals.site-requests')</a>
        @elseif ($planMode === 'purchase')
            <a href="{{ route('customer.organizations.orders', $organization->id) }}" @if (request()->routeIs('customer.organizations.orders', 'customer.legacy.organizations.orders', 'customer.checkout.create', 'customer.legacy.checkout.create')) aria-current="page" @endif>@copy('pages.customer-portals.orders')</a>
        @endif
        <a href="{{ route('customer.billing.show', $organization->id) }}" @if (request()->routeIs('customer.billing.show', 'customer.legacy.billing.show')) aria-current="page" @endif>@copy('pages.customer-portals.billing')</a>
        <a href="{{ route('customer.domains.index', $organization->id) }}" @if (request()->routeIs('customer.domains.*', 'customer.legacy.domains.*')) aria-current="page" @endif>@copy('pages.organizations.domains.domains')</a>
        <a href="{{ route('customer.organizations.users', $organization->id) }}" @if (request()->routeIs('customer.organizations.users', 'customer.legacy.organizations.users')) aria-current="page" @endif>@copy('pages.customer-portals.operator-users-tab')</a>
        <a href="{{ route('customer.organizations.settings', $organization->id) }}" @if (request()->routeIs('customer.organizations.settings', 'customer.legacy.organizations.settings')) aria-current="page" @endif>@copy('pages.organizations.show.settings')</a>
    @endif
</nav>
