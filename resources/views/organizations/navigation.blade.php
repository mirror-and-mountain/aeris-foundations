<nav class="section-nav" aria-label="@copy('pages.organizations.show.organization-sections')">
    <a href="{{ route('organizations.show', $organization) }}" @if (request()->routeIs('organizations.show')) aria-current="page" @endif>@copy('pages.organizations.show.services')</a>
    @if (auth('web')->user()->role !== \MM\Aeris\Enums\PortalRole::ViewOnly)
        @if (\MM\Aeris\Portal\Models\PortalSetting::current()->customer_portals_enabled)
            <a href="{{ route('organizations.users', $organization) }}" @if (request()->routeIs('organizations.users')) aria-current="page" @endif>@copy('pages.customer-portals.operator-users-tab')</a>
        @endif
    @endif
    <a href="{{ route('organizations.alerts', $organization) }}" @if (request()->routeIs('organizations.alerts')) aria-current="page" @endif>@copy('pages.organizations.show.mail')</a>
    @if (auth('web')->user()->role !== \MM\Aeris\Enums\PortalRole::ViewOnly)
        <a href="{{ route('organizations.domains', $organization) }}" @if (request()->routeIs('organizations.domains')) aria-current="page" @endif>@copy('pages.organizations.show.domains')</a>
        <a href="{{ route('organizations.api', $organization) }}" @if (request()->routeIs('organizations.api')) aria-current="page" @endif>@copy('pages.settings.api.title')</a>
        @if (auth('web')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin && app(\MM\Aeris\Features\Features::class)->enabled('aeris.wordpress-hosting'))
            <a href="{{ route('organizations.workers', $organization) }}" @if (request()->routeIs('organizations.workers')) aria-current="page" @endif>@copy('pages.organizations.show.workers')</a>
        @endif
        <a href="{{ route('organizations.settings', $organization) }}" @if (request()->routeIs('organizations.settings')) aria-current="page" @endif>@copy('pages.organizations.show.settings')</a>
    @endif
    @foreach (app(\MM\Aeris\Features\Features::class)->navigation('organization', request(), $organization) as $item)
        <a href="{{ $item['href'] }}" @if ($item['current']) aria-current="page" @endif>{{ $item['label'] }}</a>
    @endforeach
    @if (app(\MM\Aeris\Features\Features::class)->allowed(\MM\Aeris\Features\Scope::Organization, request(), $organization))
        @foreach (app(\MM\Aeris\Features\Features::class)->all() as $feature)
            @if (app(\MM\Aeris\Features\FeatureSettings::class)->definitions($feature, $organization) !== [])
                <a href="{{ route('organizations.extensions.settings', ['organization' => $organization, 'feature' => $feature->id]) }}" @if (request()->routeIs('organizations.extensions.settings') && request()->route('feature') === $feature->id) aria-current="page" @endif>{{ $feature->title }}</a>
            @endif
        @endforeach
    @endif
</nav>
