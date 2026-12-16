@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.workers.bundle-status.text-worker-bundle-status'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('workers.index') }}">@copy('pages.workers.show.a-worker-connections')</a> / <span aria-current="page">@copy('pages.workers.bundle-status.h1-worker-bundle') {{ $build->parameters['name'] }}</span></nav>
    <h1>@copy('pages.workers.bundle-status.h1-worker-bundle') {{ $build->parameters['name'] }}</h1>
    @if ($build->expires_at->isPast())
        <p>@copy('pages.workers.bundle-status.p-this-build-download-expired-remove-its-unused')</p>
    @elseif (in_array($build->state, ['queued', 'building']))
        <p>@copy('pages.workers.bundle-status.p-state') {{ $build->state }}@copy('pages.workers.bundle-status.p-this-page-checks-progress-every-five-seconds')</p>
        <script>setTimeout(() => window.location.reload(), 5000);</script>
    @elseif ($build->state === 'ready')
        <p>@copy('pages.workers.bundle-status.p-ready-this-private-download-expires') {{ $build->expires_at->format('j M Y, H:i T') }} @copy('pages.workers.bundle-status.p-and-can-be-claimed-only-once-protect')</p>
        <form method="post" action="{{ route('workers.bundle.download', $build) }}" x-data="{claimed:false}" x-on:submit="if (claimed) $event.preventDefault(); else claimed = true">
            @csrf
            <button type="submit" :disabled="claimed">@copy('pages.workers.bundle-status.button-download-private-bundle-once')</button>
            <p x-cloak x-show="claimed" role="status">@copy('pages.workers.bundle-status.download-started')</p>
        </form>
    @else
        <p>@copy('pages.workers.bundle-status.p-state') {{ $build->state }}. {{ $build->error }}</p>
        <p>@copy('pages.workers.bundle-status.p-a-consumed-or-interrupted-download-cannot-be')</p>
    @endif
    <p><a href="{{ route('workers.index') }}">@copy('pages.workers.bundle-status.a-worker-connections-and-connection-check')</a></p>
@endsection
