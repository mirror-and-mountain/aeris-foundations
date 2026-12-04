@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('management.setup.portal-setup'))
@section('content')
    <nav aria-label="@copy('management.setup.breadcrumb')"><a href="{{ route('sites.index') }}">@copy('management.setup.dashboard')</a> / <span aria-current="page">@copy('management.setup.setup')</span></nav>
    <h1>@copy('management.setup.set-up-your-portal')</h1>
    <p class="muted">@copy('management.setup.you-can-leave-this-guide-and-return')</p>
    <nav class="section-nav" aria-label="@copy('management.setup.setup-steps')">
        <a href="{{ route('management.setup') }}" @if ($step === 'worker') aria-current="step" @endif>@copy('management.setup.1-connect-a-worker')</a>
        <a href="{{ route('management.setup', ['step' => 'domains']) }}" @if ($step === 'domains') aria-current="step" @endif>@copy('management.setup.2-choose-site-addresses')</a>
    </nav>
    @if ($step === 'worker')
        <section class="card">
            <h2>@copy('management.setup.1-connect-a-worker') @include('aeris::guides.trigger', ['guide' => 'management.setup.1-connect-a-worker', 'title' => \MM\Aeris\Support\Copy::text('management.setup.1-connect-a-worker')])</h2>

            <p>{{ $hasWorker ? \MM\Aeris\Support\Copy::text('management.setup.a-worker-connection-is-already-saved-check') : \MM\Aeris\Support\Copy::text('management.setup.no-worker-has-been-added-yet-site') }}</p>
            <a class="button" href="{{ route($hasWorker ? 'workers.index' : 'workers.create') }}">{{ $hasWorker ? \MM\Aeris\Support\Copy::text('management.setup.view-workers') : \MM\Aeris\Support\Copy::text('management.setup.add-a-worker') }}</a>

            <p><a href="{{ route('management.setup', ['step' => 'domains']) }}">@copy('management.setup.continue-to-site-addresses')</a></p>
        </section>
    @else
        <section class="card">
            <h2>@copy('management.setup.2-choose-site-addresses') @include('aeris::guides.trigger', ['guide' => 'management.setup.2-choose-site-addresses', 'title' => \MM\Aeris\Support\Copy::text('management.setup.2-choose-site-addresses')])</h2>


            <p>{{ $cloudflareEnabled ? \MM\Aeris\Support\Copy::text('management.setup.cloudflare-is-enabled-check-its-connection-and') : \MM\Aeris\Support\Copy::text('management.setup.cloudflare-is-not-currently-enabled') }}</p>
            <a class="button" href="{{ route('integrations.cloudflare') }}">@copy('management.setup.configure-cloudflare')</a>

        </section>
    @endif
    <form method="post" action="{{ route('management.setup.finish') }}">
        @csrf
        <button class="button button-secondary" type="submit">{{ $step === 'domains' ? \MM\Aeris\Support\Copy::text('management.setup.finish-or-skip-cloudflare') : \MM\Aeris\Support\Copy::text('management.setup.skip-setup-for-now') }}</button>
    </form>
@endsection
