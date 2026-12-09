@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.environment-runtime.title'))

@section('content')
    @php
        $siteRoute = str_replace('.environments', '', $routePrefix).'.show';
        $siteParameters = collect($parameters)->except('environment')->all();
        $active = $run && $environment->worker_action_pending === 'runtime:'.$run->id;
        $groupBlocked = $site->environments()->whereNotNull('worker_action_pending')->exists();
    @endphp
    <p><a href="{{ route($siteRoute, $siteParameters) }}" wire:navigate>@copy('pages.environment-runtime.back')</a></p>
    <h1>@copy('pages.environment-runtime.title') — {{ $environment->title }} ({{ $environment->name }})</h1>
    <p>@copy('pages.environment-runtime.intro')</p>
    <p>@copy('pages.environment-runtime.retention')</p>
    @if ($active)
        <article class="card">
            <h2>@copy('pages.environment-runtime.operation')</h2>
            <p>@copy('pages.environment-runtime.version'): {{ $run->version }}</p>
            <p>@copy('pages.environment-runtime.reference'): {{ $run->reference }}</p>
            <p>@copy('pages.environment-runtime.state'): {{ $run->state }} · @copy('pages.environment-runtime.phase'): {{ $run->phase }}</p>
            @if ($run->outcome)<p>@copy('pages.environment-runtime.outcome'): {{ $run->outcome }}</p>@endif
            @if ($run->error)<p role="alert">{{ $run->error }}</p>@endif
            <p>@copy('pages.environment-runtime.fenced')</p>
            @php($runParameters = $parameters + ['run' => $run->id])
            @if ($run->state === 'reserved')
                <form method="post" action="{{ route($routePrefix.'.runtime.submit', $runParameters) }}">@csrf<button type="submit">@copy('pages.environment-runtime.submit')</button></form>
            @endif
            @if (in_array($run->state, ['reserved', 'cancelled'], true))
                <form method="post" action="{{ route($routePrefix.'.runtime.cancel', $runParameters) }}">@csrf<button type="submit" class="button-secondary">@copy('pages.environment-runtime.cancel')</button></form>
            @endif
            @if (in_array($run->state, ['submitted', 'queued', 'running', 'unknown', 'failed', 'settled'], true))
                <form method="post" action="{{ route($routePrefix.'.runtime.check', $runParameters) }}">@csrf<button type="submit" class="button-secondary">@copy('pages.environment-runtime.check')</button></form>
            @endif
            @if (in_array($run->state, ['submitted', 'unknown'], true))
                <p>@copy('pages.environment-runtime.retry-help')</p>
                <form method="post" action="{{ route($routePrefix.'.runtime.retry', $runParameters) }}">@csrf<button type="submit" class="button-secondary">@copy('pages.environment-runtime.retry')</button></form>
            @endif
            @if ($run->state === 'failed')
                <h3>@copy('pages.environment-runtime.recovery-title')</h3>
                <p>@copy('pages.environment-runtime.recovery-warning')</p>
                <form method="post" action="{{ route($routePrefix.'.runtime.recover', $runParameters) }}" x-data="{busy: false}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                    @csrf
                    <label for="recovery-confirmation">@copy('pages.environment-runtime.confirm'): {{ $environment->worker_site_slug }}</label>
                    <input id="recovery-confirmation" name="confirmation" required autocomplete="off">
                    <label><input type="checkbox" name="confirmed" value="1" required> @copy('pages.environment-runtime.recovery-approve')</label>
                    <button type="submit" :disabled="busy">@copy('pages.environment-runtime.recover')</button>
                </form>
            @endif
        </article>
    @elseif ($groupBlocked)
        <p>@copy('pages.environment-runtime.group-fenced')</p>
    @else
        @if ($run)
            <article class="card">
                <h2>@copy('pages.environment-runtime.operation')</h2>
                <p>@copy('pages.environment-runtime.state'): {{ $run->state }} @if ($run->outcome) · @copy('pages.environment-runtime.outcome'): {{ $run->outcome }} @endif</p>
            </article>
        @endif
        <article class="card">
            <h2>@copy('pages.environment-runtime.review')</h2>
            @if ($discovery['error'])<p>{{ $discovery['error'] }}</p>@endif
            @if (count($discovery['tags']))
                <form method="post" action="{{ route($routePrefix.'.runtime.resolve', $parameters) }}" x-data="{busy: false}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                    @csrf
                    <label for="runtime-version">@copy('pages.environment-runtime.version')</label>
                    <select id="runtime-version" name="version" required>@foreach ($discovery['tags'] as $version)<option value="{{ $version }}">{{ $version }}</option>@endforeach</select>
                    <button type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.environment-runtime.review')</span><span x-cloak x-show="busy">@copy('pages.environment-runtime.resolving')</span></button>
                </form>
            @else
                <p>@copy('pages.environment-runtime.no-releases')</p>
            @endif
        </article>
        @if ($candidate)
            <article class="card">
                <h2>@copy('pages.environment-runtime.candidate')</h2>
                <p>@copy('pages.environment-runtime.current'): {{ $candidate['source']['runtime_version'] ?? '—' }} · @copy('pages.environment-runtime.database'): {{ $candidate['source']['mariadb_series'] ?? '—' }}</p>
                <p>{{ $candidate['release']['manifest']['version'] }} · @copy('pages.environment-runtime.database'): {{ $candidate['release']['manifest']['mariadb_series'] }}</p>
                <p>@copy('pages.environment-runtime.reference'): {{ $candidate['release']['reference'] }}</p>
                <form method="post" action="{{ route($routePrefix.'.runtime.start', $parameters) }}" x-data="{busy: false}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                    @csrf
                    <input type="hidden" name="version" value="{{ $candidate['release']['manifest']['version'] }}">
                    <input type="hidden" name="reference" value="{{ $candidate['release']['reference'] }}">
                    <label for="runtime-confirmation">@copy('pages.environment-runtime.confirm'): {{ $environment->worker_site_slug }}</label>
                    <input id="runtime-confirmation" name="confirmation" required autocomplete="off">
                    <label><input type="checkbox" name="confirmed" value="1" required> @copy('pages.environment-runtime.approve')</label>
                    <button type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.environment-runtime.start')</span><span x-cloak x-show="busy">@copy('pages.environment-runtime.submitting')</span></button>
                </form>
            </article>
        @endif
    @endif
@endsection
