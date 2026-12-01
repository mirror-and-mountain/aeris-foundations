@extends('aeris::sites.layout')
@section('title', 'Integrations')
@section('content')
    <h1>Integrations</h1>
    <p>Optional services used by this portal. Site hosting and SSH do not require Cloudflare.</p>
    <section class="card">
        <h2><a href="{{ route('integrations.cloudflare') }}">Cloudflare</a></h2>
        <p>{{ $cloudflare?->enabled ? 'Enabled' : 'Not enabled' }} · Account, automatic site domains, DNS and tunnels.</p>
    </section>
@endsection
