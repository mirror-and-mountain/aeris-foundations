<!doctype html>
<html lang="en">
<head>
    @include('aeris::layouts.partials.head')
    <meta name="referrer" content="no-referrer">
</head>
<body x-data="portalShell()">
    @include('aeris::layouts.partials.icons')
    <header class="app-header">
        <div class="app-header-start">
            <a class="app-brand" href="{{ route('customer.organizations.index') }}">
                @if ($branding->logo_path)<img src="{{ route('branding.logo') }}" alt="">@endif
                <span>{{ $branding->portal_name }}</span>
            </a>
        </div>
        <div class="app-header-actions">
            @include('aeris::layouts.partials.theme-toggle')
            @if (auth('customer')->check())
            <nav aria-label="Customer navigation">
                <a href="{{ route('customer.organizations.index') }}">@copy('pages.customer-portals.organizations')</a>
                <a href="{{ route('customer.account.show') }}">@copy('pages.customer-portals.account')</a>
                <form method="post" action="{{ route('customer.logout') }}">@csrf<button type="submit">@copy('pages.customer-portals.sign-out')</button></form>
            </nav>
            @endif
        </div>
    </header>
    <div class="app-shell"><main class="app-main">
            @include('aeris::components.page-notices')
            @yield('content')
    </main></div>
    @livewireScripts
</body>
</html>
