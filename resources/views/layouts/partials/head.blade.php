<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>@yield('title', $branding->portal_name)</title>
<link rel="icon" href="{{ $branding->logo_path ? route('branding.logo', ['v' => hash('sha256', $branding->logo_path)]) : asset('favicon.ico') }}">
@include('aeris::layouts.partials.theme-init')
<link rel="stylesheet" data-navigate-track href="{{ config('aeris.stylesheet') ?: asset('vendor/aeris/css/aeris.css') }}?v={{ $aerisAssetsVersion }}">
<script data-navigate-once data-navigate-track src="{{ asset('vendor/aeris/js/aeris.js') }}?v={{ $aerisAssetsVersion }}"></script>
@yield('head')
