@extends('aeris::sites.layout')
@section('title', 'Worker bundle status')
@section('content')
    <h1>Worker bundle: {{ $build->parameters['name'] }}</h1>
    @if ($build->expires_at->isPast())
        <p>This build/download expired. Remove its unused worker connection, if present, before requesting a new bundle.</p>
    @elseif (in_array($build->state, ['queued', 'building']))
        <p>State: {{ $build->state }}. This page checks progress every five seconds. If it stays queued, ask an operator to check the worker-bundles queue.</p>
        <script>setTimeout(() => window.location.reload(), 5000);</script>
    @elseif ($build->state === 'ready')
        <p>Ready. This private download expires {{ $build->expires_at->format('j M Y, H:i T') }} and can be claimed only once. Protect the archive and run install.sh on the worker host.</p>
        <form method="post" action="{{ route('workers.bundle.download', $build) }}">
            @csrf
            <button type="submit">Download private bundle once</button>
        </form>
    @else
        <p>State: {{ $build->state }}. {{ $build->error }}</p>
        <p>A consumed or interrupted download cannot be replayed. Remove its unused worker connection and rebuild if necessary.</p>
    @endif
    <p><a href="{{ route('workers.index') }}">Worker connections and connection check</a></p>
@endsection
