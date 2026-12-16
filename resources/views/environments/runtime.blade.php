@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.environment-runtime.title'))

@section('content')
    @php
        $groupBlocked = $site->environments()->whereNotNull('worker_action_pending')->exists();
    @endphp
    @include('aeris::sites.partials.breadcrumb', ['breadcrumbLabel' => \MM\Aeris\Support\Copy::text('pages.organizations.show.breadcrumb'), 'breadcrumbPage' => \MM\Aeris\Support\Copy::text('pages.environment-runtime.title').' — '.$environment->title.' ('.$environment->name.')', 'breadcrumbNavigate' => true])
    <h1>@copy('pages.environment-runtime.title') — {{ $environment->title }} ({{ $environment->name }})</h1>
    <p>@copy('pages.environment-runtime.intro')</p>
    <p>@copy('pages.environment-runtime.retention')</p>
    @if ($groupBlocked)
        <p>@copy('pages.environment-runtime.group-fenced')</p>
    @else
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
                <p>{{ $candidate['release']['manifest']['version'] }}</p>
                <p>@copy('pages.environment-runtime.reference'): {{ $candidate['release']['reference'] }}</p>
                @include('aeris::workers.runtime-components', ['manifest' => $candidate['release']['manifest']])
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
