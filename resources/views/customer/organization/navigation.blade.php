<nav class="section-nav" aria-label="@copy('pages.organizations.show.organization-sections')">
    <a href="{{ route('customer.organizations.show', $organization->id) }}" @if (request()->routeIs('customer.organizations.show', 'customer.legacy.organizations.show', 'customer.checkout.create', 'customer.legacy.checkout.create')) aria-current="page" @endif>@copy('pages.organizations.show.services')</a>
    @if ($membership->role === 'owner')
        <a href="{{ route('customer.organizations.users', $organization->id) }}" @if (request()->routeIs('customer.organizations.users', 'customer.legacy.organizations.users')) aria-current="page" @endif>@copy('pages.customer-portals.operator-users-tab')</a>
        <a href="{{ route('customer.billing.show', $organization->id) }}" @if (request()->routeIs('customer.billing.show', 'customer.legacy.billing.show', 'customer.checkout.setup', 'customer.legacy.checkout.setup', 'customer.checkout.retry', 'customer.legacy.checkout.retry', 'customer.offers.*', 'customer.legacy.offers.*')) aria-current="page" @endif>@copy('pages.customer-portals.billing')</a>
        <a href="{{ route('customer.domains.index', $organization->id) }}" @if (request()->routeIs('customer.domains.*', 'customer.legacy.domains.*')) aria-current="page" @endif>@copy('pages.organizations.domains.domains')</a>
        <a href="{{ route('customer.organizations.settings', $organization->id) }}" @if (request()->routeIs('customer.organizations.settings', 'customer.legacy.organizations.settings')) aria-current="page" @endif>@copy('pages.organizations.show.settings')</a>
    @endif
</nav>
