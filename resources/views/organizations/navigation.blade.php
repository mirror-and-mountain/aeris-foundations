<nav class="section-nav" aria-label="@copy('pages.organizations.show.organization-sections')">
    <a href="{{ route('organizations.show', $organization) }}" @if (request()->routeIs('organizations.show')) aria-current="page" @endif>@copy('pages.organizations.show.overview')</a>
    @if (auth('web')->user()->role !== \MM\Aeris\Enums\PortalRole::ViewOnly)
        <a href="{{ route('organizations.domains', $organization) }}" @if (request()->routeIs('organizations.domains')) aria-current="page" @endif>@copy('pages.organizations.show.domains')</a>
        @if (auth('web')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
            <a href="{{ route('organizations.workers', $organization) }}" @if (request()->routeIs('organizations.workers')) aria-current="page" @endif>@copy('pages.organizations.show.workers')</a>
        @endif
        <a href="{{ route('organizations.settings', $organization) }}" @if (request()->routeIs('organizations.settings')) aria-current="page" @endif>@copy('pages.organizations.show.settings')</a>
        <a href="{{ route('organizations.api', $organization) }}" @if (request()->routeIs('organizations.api')) aria-current="page" @endif>@copy('pages.settings.api.title')</a>
    @endif
    <a href="{{ route('organizations.alerts', $organization) }}" @if (request()->routeIs('organizations.alerts')) aria-current="page" @endif>@copy('pages.alerts.title')</a>
</nav>
