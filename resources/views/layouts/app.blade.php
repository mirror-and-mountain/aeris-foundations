<!doctype html>
<html lang="{{ \MM\Aeris\Support\PortalLocale::languageTag() }}">
<head>
    @include('aeris::layouts.partials.head')
    @stack('styles')
</head>
<body x-data="portalShell()" x-on:keydown.escape.window="closeMobileNavigation()">
    @php
        $managementSignedIn = auth('web')->check();
        $managementEnrollmentRequired = $managementSignedIn && \MM\Aeris\Portal\Models\PortalSetting::managementMfaRequired() && ! auth('web')->user()->hasEnabledTwoFactorAuthentication();
        $showNavigation = $managementSignedIn && ! $managementEnrollmentRequired;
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
