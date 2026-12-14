<nav class="section-nav" aria-label="@copy('pages.organizations.show.organization-sections')">
    <a href="{{ route('customer.organizations.show', $organization->id) }}" @if (request()->routeIs('customer.organizations.show', 'customer.legacy.organizations.show')) aria-current="page" @endif>@copy('pages.organizations.show.overview')</a>
    @if (in_array($membership->role, ['owner', 'site_admin'], true))
        <a href="{{ route('customer.alerts.show', $organization->id) }}" @if (request()->routeIs('customer.alerts.show', 'customer.legacy.alerts.show')) aria-current="page" @endif>@copy('pages.alerts.title')</a>
    @endif
    @if ($membership->role === 'owner')
        <a href="{{ route('customer.organizations.requests', $organization->id) }}" @if (request()->routeIs('customer.organizations.requests', 'customer.legacy.organizations.requests')) aria-current="page" @endif>@copy('pages.customer-portals.site-requests')</a>
        <a href="{{ route('customer.organizations.users', $organization->id) }}" @if (request()->routeIs('customer.organizations.users', 'customer.legacy.organizations.users')) aria-current="page" @endif>@copy('pages.customer-portals.operator-users-tab')</a>
        <a href="{{ route('customer.organizations.settings', $organization->id) }}" @if (request()->routeIs('customer.organizations.settings', 'customer.legacy.organizations.settings')) aria-current="page" @endif>@copy('pages.organizations.show.settings')</a>
    @endif
</nav>
