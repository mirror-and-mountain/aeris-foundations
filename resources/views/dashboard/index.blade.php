@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.dashboard.management-dashboard'))

@section('content')
    <h1>@copy('pages.dashboard.management-dashboard') @include('aeris::guides.trigger', ['guide' => 'dashboard.index.management-dashboard', 'title' => \MM\Aeris\Support\Copy::text('pages.dashboard.management-dashboard')])</h1>

    @if (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
        <h2>@copy('pages.integrations.index.text-integrations')</h2>
        <div class="card-grid">
            @foreach ($integrations as $provider => $connected)
                <section class="card">
                    <h3>@copy('pages.dashboard.integration-names.'.$provider)</h3>
                    @include('aeris::integrations.connection-status', ['connected' => $connected])
                    @if ($provider === 'cloudflare' && $connected)
                        <p>@copy($hostingZoneReady ? 'pages.dashboard.hosting-zone-ready' : 'pages.dashboard.hosting-zone-missing')</p>
                    @endif
                    <a class="button button-secondary" href="{{ route('settings.integrations.'.$provider) }}" wire:navigate>@copy('pages.dashboard.configure-integration', ['integration' => \MM\Aeris\Support\Copy::text('pages.dashboard.integration-names.'.$provider)])</a>
                </section>
            @endforeach
        </div>
    @endif
    <x-aeris::cards name="dashboard" />
@endsection
