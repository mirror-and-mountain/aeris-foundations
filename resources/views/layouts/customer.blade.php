<!doctype html>
<html lang="en">
<head>
    @include('aeris::layouts.partials.head')
    <meta name="referrer" content="no-referrer">
</head>
<body x-data="portalShell()" x-on:keydown.escape.window="closeMobileNavigation()">
    @php
        $customerShell = true;
        $managementEnrollmentRequired = false;
        $showNavigation = auth('customer')->check() && auth('customer')->user()->email_verified_at;
    @endphp
    @include('aeris::layouts.partials.icons')
    @include('aeris::layouts.partials.header')
    <div class="app-shell @if ($showNavigation) with-navigation @endif" :class="{ 'is-collapsed': collapsed }">
        @if ($showNavigation)
            @include('aeris::layouts.partials.sidebar')
        @endif
        <main class="app-main">
            @include('aeris::components.page-notices')
            @yield('content')
        </main>
    </div>
    @livewireScripts
</body>
</html>
