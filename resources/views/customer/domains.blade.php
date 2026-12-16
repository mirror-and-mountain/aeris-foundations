@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.organizations.domains.domains'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.domains.breadcrumb')">
        <a href="{{ route('customer.organizations.index') }}">@copy('pages.organizations.show.organizations')</a> /
        <a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> /
        <span aria-current="page">@copy('pages.organizations.domains.domains')</span>
    </nav>
    <h1>@copy('pages.organizations.domains.heading')</h1>
    @include('aeris::customer.organization.navigation')
    <p>@copy('pages.customer-portals.domain-verification-only')</p>
    @if (! $automaticDomains)
        <p class="notice">@copy('pages.organizations.domains.custom-domains-require-a-connected-cloudflare-account')</p>
    @else
        <form class="card" method="post" action="{{ route('customer.domains.store', $organization->id) }}">
            @csrf
            <label for="hostname">@copy('pages.organizations.domains.domain-name')</label>
            <input id="hostname" name="hostname" value="{{ old('hostname') }}" maxlength="233" required>
            <div class="form-actions"><button class="button" type="submit">@copy('pages.organizations.domains.add-domain')</button></div>
        </form>
    @endif
    @forelse ($domains as $domain)
        <article class="card">
            <h2>{{ $domain->hostname }}</h2>
            <h3>@copy($domain->verified_at ? 'pages.organizations.domains.ownership-verified' : 'pages.organizations.domains.1-verify-ownership')</h3>
            <p>@copy('pages.organizations.domains.at-your-domain-s-dns-provider-add')</p>
            <div class="table-scroll"><table class="data-table">
                <thead><tr><th scope="col">@copy('pages.organizations.domains.record-type')</th><th scope="col">@copy('pages.organizations.domains.record-name')</th><th scope="col">@copy('pages.organizations.domains.record-value')</th></tr></thead>
                <tbody><tr><td>TXT</td><td><code>_aeris-verification.{{ $domain->hostname }}</code></td><td><code>aeris-domain-verification={{ $domain->verification_token }}</code></td></tr></tbody>
            </table></div>
            <form class="form-actions" method="post" action="{{ route('customer.domains.verify', [$organization->id, $domain->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                @csrf
                <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.organizations.domains.check-ownership')</span><span class="spinner" x-cloak x-show="busy">@copy('pages.organizations.domains.checking-dns')</span></button>
            </form>
            @if (! $domain->cloudflareHostname)
                <details>
                    <summary>@copy('pages.organizations.domains.remove-domain')</summary>
                    <form class="form-actions" method="post" action="{{ route('customer.domains.destroy', [$organization->id, $domain->id]) }}">
                        @csrf @method('DELETE')
                        <button class="button button-secondary" type="submit">@copy('pages.organizations.domains.remove-domain')</button>
                    </form>
                </details>
            @else
                <p>@copy('pages.customer-portals.domain-resource-removal-help')</p>
            @endif
        </article>
    @empty
        <p>@copy('pages.organizations.domains.no-domains-added-yet')</p>
    @endforelse
@endsection
