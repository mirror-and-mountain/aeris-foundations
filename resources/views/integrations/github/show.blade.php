@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.integrations.github.title'))
@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'integrations'])
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('settings.integrations') }}">@copy('pages.integrations.index.text-integrations')</a> / <span aria-current="page">@copy('pages.integrations.github.title')</span></nav>
    <h1>@copy('pages.integrations.github.title')</h1>
    <p>@copy('pages.integrations.github.intro')</p>
    @php
        $settings = $integration?->enabled ? ($integration->settings ?? []) : [];
        $hasKey = $integration?->enabled && filled($integration->credentials['private_key'] ?? null);
        $source = $credentials['source'] ?? 'none';
    @endphp
    <section class="card">
        <h2>@copy('pages.integrations.github.app-title')</h2>
        <p>@copy('pages.integrations.github.source-'.$source)</p>
        @if (isset($settings['check_status']))
            <p class="field-help">@copy('pages.integrations.github.last-check', ['status' => \MM\Aeris\Support\Copy::text('pages.integrations.github.statuses.'.$settings['check_status']), 'time' => (string) ($settings['checked_at'] ?? '')])</p>
        @endif
        <details>
            <summary>@copy('pages.integrations.github.app-steps-title')</summary>
            <ol>
                @foreach (['create', 'permissions', 'key', 'install'] as $step)
                    <li>@copy('pages.integrations.github.app-steps.'.$step)</li>
                @endforeach
            </ol>
        </details>
        <form method="post" action="{{ route('settings.integrations.github.update') }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
            @csrf
            @method('PUT')
            <div class="form-grid">
                <label for="github-app-id">@copy('pages.integrations.github.fields.app_id')
                    <input id="github-app-id" name="app_id" value="{{ old('app_id', $settings['app_id'] ?? '') }}" inputmode="numeric" maxlength="20" autocomplete="off" required>
                </label>
                <label for="github-installation-id">@copy('pages.integrations.github.fields.installation_id')
                    <input id="github-installation-id" name="installation_id" value="{{ old('installation_id', $settings['installation_id'] ?? '') }}" inputmode="numeric" maxlength="20" autocomplete="off" required>
                </label>
                @if ($connectorsAvailable)
                    <label for="github-default-connector">@copy('pages.integrations.github.fields.default_connector_id')
                        <select id="github-default-connector" name="default_connector_id">
                            <option value="">@copy('pages.integrations.github.default-connector-none')</option>
                            @foreach ($connectors as $connector)
                                <option value="{{ $connector->id }}" @selected((string) old('default_connector_id', $settings['default_connector_id'] ?? '') === (string) $connector->id)>{{ $connector->name }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </div>
            @if ($connectorsAvailable)
                <p class="field-help">@copy('pages.integrations.github.connectors.default-help')</p>
            @endif
            <label for="github-private-key">@copy('pages.integrations.github.fields.private_key')</label>
            <textarea id="github-private-key" name="private_key" rows="6" maxlength="16384" autocomplete="off" spellcheck="false" placeholder="-----BEGIN RSA PRIVATE KEY-----" @if (! $hasKey) required @endif></textarea>
            <p class="field-help">@if ($hasKey)@copy('pages.integrations.github.key-saved') @endif@copy('pages.integrations.github.private-key-help')</p>
            <div class="form-actions">
                <button type="submit" :disabled="busy">@copy('pages.integrations.github.save')</button>
            </div>
        </form>
        <div class="form-actions">
            <form method="post" action="{{ route('settings.integrations.github.check') }}">
                @csrf
                <button type="submit" class="button-secondary">@copy('pages.integrations.github.check')</button>
            </form>
            @if ($integration)
                <form method="post" action="{{ route('settings.integrations.github.destroy') }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="button-danger">@copy('pages.integrations.github.disconnect')</button>
                </form>
            @endif
        </div>
        @if ($integration)
            <p class="field-help">@copy('pages.integrations.github.disconnect-help')</p>
        @endif
    </section>

    <h2>@copy('pages.integrations.github.connectors.title')</h2>
    @if (! $connectorsAvailable)
        <p>@copy('pages.integrations.github.connectors-unavailable')</p>
    @else
        <p>@copy('pages.integrations.github.connectors.intro')</p>
        <details>
            <summary>@copy('pages.integrations.github.connectors.private-title')</summary>
            <ol>
                @foreach (['private-template', 'private-install', 'private-installation-id', 'private-helper', 'private-check'] as $step)
                    <li>@copy('pages.integrations.github.connectors.'.$step)</li>
                @endforeach
            </ol>
        </details>
        @if (! isset($settings['default_connector_id']))
            <p class="field-help">
                @if ($environmentTarget)
                    @copy('pages.integrations.github.connectors.default-environment', ['target' => $environmentTarget['repository'].' / '.$environmentTarget['workflow'].' @ '.$environmentTarget['ref'].' ('.$environmentTarget['environment'].')'])
                @else
                    @copy('pages.integrations.github.connectors.default-missing')
                @endif
            </p>
        @endif
        @foreach ($connectors as $connector)
            <section class="card">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3>{{ $connector->name }}</h3>
                    <span>
                        @if ($connector->check_status)
                            @copy('pages.integrations.github.connectors.statuses.'.$connector->check_status)
                            @if ($connector->check_visibility)
                                / @copy('pages.integrations.github.connectors.visibility.'.$connector->check_visibility)
                            @endif
                            / {{ $connector->checked_at }}
                        @else
                            @copy('pages.integrations.github.connectors.unchecked')
                        @endif
                    </span>
                </div>
                <p class="field-help">@copy('pages.integrations.github.connectors.usage', ['count' => (int) ($usage[$connector->id] ?? 0)])</p>
                <form method="post" action="{{ route('settings.integrations.github.connectors.update', $connector->id) }}">
                    @csrf
                    @method('PUT')
                    @include('aeris::integrations.github.connector-fields', ['values' => $connector, 'prefix' => 'connector-'.$connector->id])
                    <div class="form-actions">
                        <button type="submit">@copy('pages.integrations.github.connectors.save')</button>
                    </div>
                </form>
                <div class="form-actions">
                    <form method="post" action="{{ route('settings.integrations.github.connectors.check', $connector->id) }}">
                        @csrf
                        <button type="submit" class="button-secondary">@copy('pages.integrations.github.connectors.check')</button>
                    </form>
                    @if ((int) ($usage[$connector->id] ?? 0) === 0 && (int) ($settings['default_connector_id'] ?? 0) !== (int) $connector->id)
                        <form method="post" action="{{ route('settings.integrations.github.connectors.destroy', $connector->id) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="button-danger">@copy('pages.integrations.github.connectors.delete')</button>
                        </form>
                    @endif
                </div>
            </section>
        @endforeach
        <section class="card">
            <h3>@copy('pages.integrations.github.connectors.add')</h3>
            <form method="post" action="{{ route('settings.integrations.github.connectors.store') }}">
                @csrf
                <input type="hidden" name="_connector_form" value="new">
                @include('aeris::integrations.github.connector-fields', ['values' => (object) (old('_connector_form') === 'new' ? old() : []), 'prefix' => 'connector-new'])
                <div class="form-actions">
                    <button type="submit">@copy('pages.integrations.github.connectors.add')</button>
                </div>
            </form>
        </section>
    @endif
@endsection
