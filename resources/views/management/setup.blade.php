@extends('aeris::sites.layout')
@section('title', 'Portal setup')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('sites.index') }}">Dashboard</a> / <span aria-current="page">Setup</span></nav>
    <h1>Set up your portal</h1>
    <p class="muted">You can leave this guide and return to it from portal settings at any time.</p>
    <nav class="section-nav" aria-label="Setup steps">
        <a href="{{ route('management.setup') }}" @if ($step === 'worker') aria-current="step" @endif>1. Connect a worker</a>
        <a href="{{ route('management.setup', ['step' => 'domains']) }}" @if ($step === 'domains') aria-current="step" @endif>2. Choose site addresses</a>
    </nav>
    @if ($step === 'worker')
        <section class="card">
            <h2>1. Connect a worker</h2>
            <p>A worker runs your sites. Install one on this machine or another host, then add its connection details to the portal.</p>
            <p>{{ $hasWorker ? 'A worker connection is already saved. Check its connection before creating sites.' : 'No worker has been added yet. Site creation is unavailable until a worker is connected.' }}</p>
            <a class="button" href="{{ route($hasWorker ? 'workers.index' : 'workers.create') }}">{{ $hasWorker ? 'View workers' : 'Add a worker' }}</a>
            <p class="muted">For organization sites, assign the worker to the organization too.</p>
            <p><a href="{{ route('management.setup', ['step' => 'domains']) }}">Continue to site addresses</a></p>
        </section>
    @else
        <section class="card">
            <h2>2. Choose site addresses</h2>
            <p>Cloudflare is optional. Without it, sites use a worker-local address by default; those addresses work in a browser on the worker host, not automatically on other devices.</p>
            <p>To give sites public addresses, connect Cloudflare and enable automatic domains. Aeris can create site addresses and tunnels, and guide customers through connecting domains they own. Your workers need cloudflared installed.</p>
            <p>{{ $cloudflareEnabled ? 'Cloudflare is enabled. Check its connection and automatic-domain setting.' : 'Cloudflare is not currently enabled.' }}</p>
            <a class="button" href="{{ route('integrations.cloudflare') }}">Configure Cloudflare</a>
            <p class="muted">The Cloudflare page explains how to find your account and zone IDs, create a token, and prepare Cloudflare for SaaS if customers will use their own domains.</p>
        </section>
    @endif
    <form method="post" action="{{ route('management.setup.finish') }}">
        @csrf
        <button class="button button-secondary" type="submit">{{ $step === 'domains' ? 'Finish or skip Cloudflare' : 'Skip setup for now' }}</button>
    </form>
@endsection
