@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.integrations.umami.title'))
@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'integrations'])
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('settings.integrations') }}">@copy('pages.integrations.index.text-integrations')</a> / <span aria-current="page">@copy('pages.integrations.umami.title')</span></nav>
    <h1>@copy('pages.integrations.umami.title')</h1>
    <p>@copy('pages.integrations.umami.intro')</p>
    @php
        $settings = $integration?->enabled ? ($integration->settings ?? []) : [];
        $hasPassword = $integration?->enabled && filled($integration->credentials['password'] ?? null);
        $defaults = $source === 'environment' ? $credentials : [];
    @endphp
    <section class="card">
        <h2>@copy('pages.integrations.umami.connection-title') @include('aeris::guides.trigger', ['guide' => 'integrations.umami.setup', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.umami.guide')])</h2>
        <p>@copy('pages.integrations.umami.source-'.$source)</p>
        @if (isset($settings['check_status']))
            <p class="field-help">@copy('pages.integrations.umami.last-check', ['status' => \MM\Aeris\Support\Copy::text('pages.integrations.umami.statuses.'.$settings['check_status']), 'time' => (string) ($settings['checked_at'] ?? '')])</p>
        @endif
        <form method="post" action="{{ route('settings.integrations.umami.update') }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
            @csrf
            @method('PUT')
            <div class="form-grid">
                <label for="umami-url">@copy('pages.integrations.umami.fields.url')
                    <input id="umami-url" name="url" type="url" value="{{ old('url', $settings['url'] ?? $defaults['url'] ?? '') }}" maxlength="255" autocomplete="off" placeholder="http://analytics:3000" required>
                </label>
                <label for="umami-public-url">@copy('pages.integrations.umami.fields.public_url')
                    <input id="umami-public-url" name="public_url" type="url" value="{{ old('public_url', $settings['public_url'] ?? $defaults['public_url'] ?? '') }}" maxlength="255" autocomplete="off" placeholder="https://analytics.example.com" required>
                </label>
            </div>
            <p class="field-help">@copy('pages.integrations.umami.url-help')</p>
            <div class="form-grid">
                <label for="umami-username">@copy('pages.integrations.umami.fields.username')
                    <input id="umami-username" name="username" value="{{ old('username', $settings['username'] ?? $defaults['username'] ?? 'admin') }}" maxlength="255" autocomplete="off" required>
                </label>
                <label for="umami-password">@copy('pages.integrations.umami.fields.password')
                    <input id="umami-password" name="password" type="password" maxlength="255" autocomplete="new-password" @if (! $hasPassword) required @endif>
                </label>
            </div>
            <p class="field-help">@if ($hasPassword)@copy('pages.integrations.umami.password-saved') @endif@copy('pages.integrations.umami.password-help')</p>
            <div class="form-actions">
                <button type="submit" :disabled="busy">@copy('pages.integrations.umami.save')</button>
            </div>
        </form>
        <div class="form-actions">
            <form method="post" action="{{ route('settings.integrations.umami.check') }}">
                @csrf
                <button type="submit" class="button-secondary">@copy('pages.integrations.umami.check')</button>
            </form>
            @if ($integration)
                <form method="post" action="{{ route('settings.integrations.umami.destroy') }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button-danger">@copy('pages.integrations.umami.disconnect')</button>
                </form>
            @endif
        </div>
        @if ($integration)
            <p class="field-help">@copy('pages.integrations.umami.disconnect-help')</p>
        @endif
    </section>
    <section class="card">
        <h2>@copy('pages.integrations.umami.access-title')</h2>
        <p>@copy('pages.integrations.umami.access-intro')</p>
        <ul>
            <li>@copy('pages.integrations.umami.access-operators')</li>
            <li>@copy('pages.integrations.umami.access-customers')</li>
            <li>@copy('pages.integrations.umami.access-plans')</li>
        </ul>
    </section>
@endsection
