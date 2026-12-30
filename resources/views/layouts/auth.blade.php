<!doctype html>
<html lang="{{ \MM\Aeris\Support\PortalLocale::languageTag() }}">
<head>
    @include('aeris::layouts.partials.head')
</head>
<body x-data="portalShell()">
    @include('aeris::layouts.partials.icons')
    <div class="auth-theme">
        @include('aeris::layouts.partials.theme-toggle')
    </div>
    <main class="auth-main">
        <a class="auth-brand" href="@yield('auth-brand-url', route('sites.index'))">
            @if ($branding->logo_path)
                <img src="{{ route('branding.logo') }}" alt="">
            @endif
            <span>{{ $branding->portal_name }}</span>
        </a>
        @yield('content')
        @php($pageNotices = $__env->yieldPushContent('page-notices'))
        @if ($pageNotices !== '')
            {!! $pageNotices !!}
        @else
            {{-- Sign-in forms show errors inline; a details dialog only gets in the way. --}}
            @include('aeris::components.page-notices', ['noticeDetails' => false])
        @endif
    </main>
    @include('aeris::guides.drawer')
    @livewireScripts
</body>
</html>
