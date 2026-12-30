<!doctype html>
<html lang="{{ \MM\Aeris\Support\PortalLocale::languageTag() }}">
<head>
    @include('aeris::layouts.partials.head')
    <meta name="referrer" content="no-referrer">
    @stack('styles')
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
            @php($pageNotices = $__env->yieldPushContent('page-notices'))
            @if ($pageNotices !== '')
                {!! $pageNotices !!}
            @else
                @include('aeris::components.page-notices')
            @endif
            @yield('content')
        </main>
    </div>
    @include('aeris::guides.drawer')
    @livewireScripts
    @stack('scripts')
</body>
</html>
