@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('integrations.index.text-integrations'))
@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'integrations'])
    <h2>@copy('integrations.index.text-integrations') @include('aeris::guides.trigger', ['guide' => 'integrations.index.overview', 'title' => \MM\Aeris\Support\Copy::text('integrations.index.text-integrations')])</h2>
    <section class="card">
        <h3><a href="{{ route('settings.integrations.cloudflare') }}">@copy('integrations.index.a-cloudflare')</a></h3>
        <p>{{ $cloudflare?->connected() ? \MM\Aeris\Support\Copy::text('integrations.index.text-connected') : \MM\Aeris\Support\Copy::text('integrations.index.text-not-connected') }}</p>
        <p>@copy('integrations.index.p-domains-and-tunnels') {{ ($cloudflare?->settings['domains_enabled'] ?? $cloudflare?->enabled) ? \MM\Aeris\Support\Copy::text('integrations.index.text-enabled') : \MM\Aeris\Support\Copy::text('integrations.index.text-disabled') }}@copy('integrations.index.p-r2-backup-storage') {{ ($cloudflare?->settings['storage_enabled'] ?? false) ? \MM\Aeris\Support\Copy::text('integrations.index.text-enabled') : \MM\Aeris\Support\Copy::text('integrations.index.text-disabled') }}.</p>
    </section>
@endsection
