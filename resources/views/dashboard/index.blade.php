@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.dashboard.management-dashboard'))

@section('content')
    <h1>@copy('pages.dashboard.management-dashboard') @include('aeris::guides.trigger', ['guide' => 'dashboard.index.management-dashboard', 'title' => \MM\Aeris\Support\Copy::text('pages.dashboard.management-dashboard')])</h1>

    @if ($showSetup && $wordpressHostingEnabled) @include('aeris::setup.introduction') @endif
    <div class="card-grid">
    @if (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
        @if ($wordpressHostingEnabled)
        <section class="card">
            <h2>@copy('pages.dashboard.cloudflare')</h2>
            <div class="dashboard-integration-status">
                <p>{{ $cloudflareConnected ? \MM\Aeris\Support\Copy::text('pages.dashboard.cloudflare-connected') : \MM\Aeris\Support\Copy::text('pages.dashboard.cloudflare-not-connected') }}</p>
                @if ($cloudflareConnected)
                    <p>{{ $cloudflareZoneVerified ? \MM\Aeris\Support\Copy::text('pages.dashboard.cloudflare-zone-verified') : \MM\Aeris\Support\Copy::text('pages.dashboard.cloudflare-zone-not-verified') }}</p>
                    <p>{{ $cloudflareDomainsEnabled ? \MM\Aeris\Support\Copy::text('pages.dashboard.cloudflare-domains-enabled') : \MM\Aeris\Support\Copy::text('pages.dashboard.cloudflare-domains-not-enabled') }}</p>
                @endif
            </div>
            <a class="button button-secondary" href="{{ route('settings.integrations.cloudflare') }}" wire:navigate>@copy('pages.dashboard.configure-cloudflare')</a>
        </section>
        @endif
        @if ($customerServicesEnabled)
            <section class="card">
                <h2>@copy('pages.dashboard.stripe')</h2>
                <p>{{ $stripeConfigured ? \MM\Aeris\Support\Copy::text('pages.dashboard.stripe-configured') : \MM\Aeris\Support\Copy::text('pages.dashboard.stripe-not-configured') }}</p>
                <a class="button button-secondary" href="{{ route('settings.integrations.stripe') }}" wire:navigate>@copy('pages.dashboard.configure-stripe')</a>
            </section>
        @endif
    @endif
    </div>
    <x-aeris::cards name="dashboard" />
@endsection
