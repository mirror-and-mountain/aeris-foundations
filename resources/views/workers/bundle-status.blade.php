@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('workers.bundle-status.text-worker-bundle-status'))
@section('content')
    <h1>@copy('workers.bundle-status.h1-worker-bundle') {{ $build->parameters['name'] }}</h1>
    @if ($build->expires_at->isPast())
        <p>@copy('workers.bundle-status.p-this-build-download-expired-remove-its-unused')</p>
    @elseif (in_array($build->state, ['queued', 'building']))
        <p>@copy('workers.bundle-status.p-state') {{ $build->state }}@copy('workers.bundle-status.p-this-page-checks-progress-every-five-seconds')</p>
        <script>setTimeout(() => window.location.reload(), 5000);</script>
    @elseif ($build->state === 'ready')
        <p>@copy('workers.bundle-status.p-ready-this-private-download-expires') {{ $build->expires_at->format('j M Y, H:i T') }} @copy('workers.bundle-status.p-and-can-be-claimed-only-once-protect')</p>
        <form method="post" action="{{ route('workers.bundle.download', $build) }}">
            @csrf
            <button type="submit">@copy('workers.bundle-status.button-download-private-bundle-once')</button>
        </form>
    @else
        <p>@copy('workers.bundle-status.p-state') {{ $build->state }}. {{ $build->error }}</p>
        <p>@copy('workers.bundle-status.p-a-consumed-or-interrupted-download-cannot-be')</p>
    @endif
    <p><a href="{{ route('workers.index') }}">@copy('workers.bundle-status.a-worker-connections-and-connection-check')</a></p>
@endsection
