@extends('aeris::sites.layout')
@section('title', 'Organization domains')
@section('content')
    @php($domainRoutePrefix = request()->routeIs('user.*') ? 'user.organizations' : 'organizations')
    <h1>{{ $organization->name }}: domains</h1>
    <p><a href="{{ route($domainRoutePrefix.'.show', $organization->id) }}">Back to organization</a></p>
    <p>Verify control with a DNS TXT record. Verification does not configure DNS routing, certificates, or hosting.</p>
    @if ($organization->domain_limit !== null)
        <p>Domain claims: {{ $domains->count() }} of {{ $organization->domain_limit }}.</p>
    @endif
    @if (session('status')) <p class="notice" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <form class="card" method="post" action="{{ route($domainRoutePrefix.'.domains.store', $organization->id) }}">
        @csrf
        <label for="hostname">Domain name</label>
        <input id="hostname" name="hostname" value="{{ old('hostname') }}" maxlength="233" required>
        <small>Enter an ASCII domain name without a URL, port or wildcard.</small>
        <button class="button" type="submit">Add domain</button>
    </form>
    @forelse ($domains as $domain)
        <article class="card">
            <h2>{{ $domain->hostname }}</h2>
            @if ($domain->verified_at)
                <p>Ownership verified {{ $domain->verified_at->toDateTimeString() }}. DNS routing and TLS are not configured by this step.</p>
            @else
                <p>Ownership not verified.</p>
            @endif
            <p>Add this TXT record with your DNS provider:</p>
            <p>Name: <code>_aeris-verification.{{ $domain->hostname }}</code><br>
                Value: <code>aeris-domain-verification={{ $domain->verification_token }}</code></p>
            <form method="post" action="{{ route($domainRoutePrefix.'.domains.verify', [$organization->id, $domain->id]) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                @csrf
                <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">Verify DNS</span><span class="spinner" x-cloak x-show="busy">Checking DNS…</span></button>
            </form>
            @if ($domain->cloudflareHostname)
                <p>Cloudflare setup is associated with this domain. Contact a management user before removing it.</p>
            @else
                <form method="post" action="{{ route($domainRoutePrefix.'.domains.destroy', [$organization->id, $domain->id]) }}">
                    @csrf @method('DELETE')
                    @if ($domainRoutePrefix === 'organizations')
                        <label>Type {{ $domain->hostname }} to confirm removal<input name="confirmation" required></label>
                    @endif
                    <button type="submit">Remove domain claim</button>
                </form>
            @endif
        </article>
    @empty
        <p>No domains added yet.</p>
    @endforelse
@endsection
