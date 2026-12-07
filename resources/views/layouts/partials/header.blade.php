<header class="app-header">
    <div class="app-header-start">
        @if ($showNavigation)
            <button class="mobile-menu-toggle" type="button" x-ref="mobileMenuToggle" x-cloak x-on:click="mobileOpen = !mobileOpen" :aria-expanded="mobileOpen.toString()" aria-controls="portal-sidebar" :aria-label="mobileOpen ? @js(\MM\Aeris\Support\Copy::text('pages.layout.action-close-navigation')) : @js(\MM\Aeris\Support\Copy::text('pages.layout.action-open-navigation'))"><svg class="nav-icon" aria-hidden="true"><use href="#icon-menu"></use></svg></button>
        @endif
        <a class="app-brand" href="{{ route($managementEnrollmentRequired ? 'management.security' : 'sites.index') }}" wire:navigate>
            @if ($branding->logo_path)
                <img src="{{ route('branding.logo') }}" alt="">
            @endif
            <span>{{ $branding->portal_name }}</span>
        </a>
    </div>
    <div class="app-header-actions">
        @include('aeris::layouts.partials.theme-toggle')
        @if ($managementSignedIn)
            <nav aria-label="{{ \MM\Aeris\Support\Copy::text('pages.layout.text-user-account') }}">
                <details class="account-menu-wrapper" x-data x-on:click.outside="$el.removeAttribute('open')" x-on:keydown.escape.stop="$el.removeAttribute('open'); $refs.accountToggle.focus()">
                    <summary class="account-toggle" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.layout.aria-label-account-menu') }}" x-ref="accountToggle">
                        <svg class="nav-icon" aria-hidden="true"><use href="#icon-account"></use></svg>
                    </summary>
                    <div class="account-menu">
                        <span class="account-menu-name">{{ auth('web')->user()->name }}</span>
                        <span class="account-menu-meta">{{ auth('web')->user()->email }}</span>
                        <a href="{{ route('management.security') }}">@copy('pages.layout.a-manage-account')</a>
                        <form method="post" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit">@copy('pages.layout.button-sign-out')</button>
                        </form>
                    </div>
                </details>
            </nav>
        @endif
    </div>
</header>
