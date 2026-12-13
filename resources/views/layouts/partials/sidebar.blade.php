@php
    $superAdmin = auth('web')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin;
    $link = fn (string $route, array|string $current, string $icon, string $label, bool $navigate = true) => [
        'href' => route($route),
        'current' => request()->routeIs(...(array) $current),
        'icon' => $icon,
        'label' => $label,
        'navigate' => $navigate,
    ];
    $text = fn (string $key) => \MM\Aeris\Support\Copy::text($key);

    $workspace = [];
    if ($branding->organizationsEnabled()) {
        if ($superAdmin) $workspace[] = $link('sites.index', 'sites.index', 'dashboard', $text('pages.layout.text-dashboard'));
        $workspace[] = $link('organizations.index', 'organizations.*', 'organizations', $text('pages.layout.text-organizations'));
        if ($superAdmin && $branding->localSitesVisible()) $workspace[] = $link('sites.local', ['sites.local', 'sites.create', 'sites.show', 'sites.delete'], 'sites', $text('pages.layout.text-local-sites'));
    } elseif ($superAdmin && $branding->localSitesVisible()) {
        $workspace[] = $link('sites.index', 'sites.*', 'sites', $text('pages.layout.text-sites'));
    }
    $workspace[] = $link('backups.index', 'backups.*', 'backup', $text('pages.layout.text-backups'));
    $workspace = [...$workspace, ...app(\MM\Aeris\Features\Features::class)->navigation('workspace', request())];

    $administration = $superAdmin ? [
        $link('management.users.index', 'management.users.*', 'portal-users', $text('pages.layout.text-users'), false),
        $link('workers.index', ['workers.*', 'infrastructure.*'], 'workers', $text('pages.infrastructure.title')),
        $link('logs.index', 'logs.*', 'logs', $text('pages.settings.logs.navigation')),
        $link('settings.edit', ['settings.*', 'integrations.*'], 'settings', $text('pages.layout.text-settings')),
    ] : [];

    $groups = array_filter([
        $text('pages.layout.nav-group-workspace') => $workspace,
        $text('pages.layout.nav-group-administration') => $administration,
    ]);
@endphp
<div class="app-sidebar-backdrop" x-cloak x-show="mobileOpen" x-on:click="closeMobileNavigation()"></div>
<aside id="portal-sidebar" class="app-sidebar" :class="{ 'is-open': mobileOpen }">
    <nav aria-label="{{ $text('pages.layout.aria-label-portal-navigation') }}">
        @foreach ($groups as $title => $links)
            <div class="nav-group">
                <p class="nav-group-title">{{ $title }}</p>
                <ul class="nav-list">
                    @foreach ($links as $item)
                        @include('aeris::layouts.partials.nav-link', $item)
                    @endforeach
                </ul>
            </div>
        @endforeach
    </nav>
    <button type="button" class="sidebar-toggle" x-cloak x-on:click="toggleSidebar()" :aria-label="collapsed ? @js($text('pages.layout.action-expand-sidebar')) : @js($text('pages.layout.action-collapse-sidebar'))" :aria-expanded="(!collapsed).toString()">
        <svg class="nav-icon" aria-hidden="true"><use href="#icon-collapse"></use></svg>
        <span class="nav-label">@copy('pages.layout.action-collapse-sidebar')</span>
    </button>
</aside>
