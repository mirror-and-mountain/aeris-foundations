@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.workers.runtime.title'))

@section('content')
    <p><a href="{{ route('workers.show', $worker) }}" wire:navigate>@copy('pages.workers.runtime.back')</a></p>
    <h1>@copy('pages.workers.runtime.title') — {{ $worker->name }}</h1>
    <article class="card">
        <h2>@copy('pages.workers.runtime.current')</h2>
        @if ($runtimeError)
            <p>{{ $runtimeError }}</p>
        @elseif ($default)
            <p>{{ $default['manifest']['version'] }} · @copy('pages.workers.runtime.database'): {{ $default['manifest']['mariadb_series'] }}</p>
            <p>{{ $default['reference'] }}</p>
            @include('aeris::workers.runtime-components', ['manifest' => $default['manifest']])
        @else
            <p>@copy('pages.workers.runtime.not-configured')</p>
        @endif
        <p>@copy('pages.workers.runtime.scope')</p>
        <p>@copy('pages.workers.runtime.environment-upgrades')</p>
    </article>
    <article class="card">
        <h2>@copy('pages.workers.runtime.review')</h2>
        @if ($discovery['error']) <p>{{ $discovery['error'] }}</p> @endif
        @if (count($discovery['tags']))
            <form method="post" action="{{ route('workers.runtime.resolve', $worker) }}" x-data="{busy: false}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                @csrf
                <label for="runtime-version">@copy('pages.workers.runtime.version')</label>
                <select id="runtime-version" name="version" required>@foreach ($discovery['tags'] as $version)<option value="{{ $version }}">{{ $version }}</option>@endforeach</select>
                <button type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.workers.runtime.resolve')</span><span x-cloak x-show="busy">@copy('pages.workers.runtime.resolving')</span></button>
            </form>
        @else
            <p>@copy('pages.workers.runtime.no-releases')</p>
        @endif
    </article>
    @if ($candidate)
        <article class="card">
            <h2>@copy('pages.workers.runtime.candidate')</h2>
            <p>{{ $candidate['manifest']['version'] }} · @copy('pages.workers.runtime.database'): {{ $candidate['manifest']['mariadb_series'] }}</p>
            <p>@copy('pages.workers.runtime.reference'): {{ $candidate['reference'] }}</p>
            @include('aeris::workers.runtime-components', ['manifest' => $candidate['manifest']])
            <form method="post" action="{{ route('workers.runtime.default', $worker) }}" x-data="{busy: false}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                @csrf
                <input type="hidden" name="version" value="{{ $candidate['manifest']['version'] }}">
                <input type="hidden" name="reference" value="{{ $candidate['reference'] }}">
                <label for="runtime-confirmation">@copy('pages.workers.runtime.confirmation'): {{ $worker->name }}</label>
                <input id="runtime-confirmation" name="confirmation" required autocomplete="off">
                <button type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.workers.runtime.select')</span><span x-cloak x-show="busy">@copy('pages.workers.runtime.selecting')</span></button>
            </form>
        </article>
    @endif
@endsection
