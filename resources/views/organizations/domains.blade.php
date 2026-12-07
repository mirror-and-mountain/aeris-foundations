@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.organizations.domains.organization-domains'))
@section('content')
    @php
        $domainRoutePrefix = 'organizations';
    @endphp
    <nav aria-label="@copy('pages.organizations.domains.breadcrumb')"><a href="{{ route($domainRoutePrefix.'.show', $organization->id) }}">{{ $organization->name }}</a> / <span aria-current="page">@copy('pages.organizations.domains.domains')</span></nav>
    <h1>@copy('pages.organizations.domains.heading') @include('aeris::guides.trigger', ['guide' => 'organizations.domains.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.organizations.domains.heading')])</h1>
    @include('aeris::organizations.navigation')
    @if (! $automaticDomains)
        <p class="notice">@copy('pages.organizations.domains.custom-domains-require-a-connected-cloudflare-account')</p>
    @endif
    @if ($organization->domain_limit !== null)
        <p>@copy('pages.organizations.domains.domain-claims') {{ $domains->count() }} @copy('pages.organizations.domains.of') {{ $organization->domain_limit }}.</p>
    @endif
    @if ($automaticDomains)
    <form class="card" method="post" action="{{ route($domainRoutePrefix.'.domains.store', $organization->id) }}">
        @csrf
        <label for="hostname">@copy('pages.organizations.domains.domain-name')</label>
        <input id="hostname" name="hostname" value="{{ old('hostname') }}" maxlength="233" required>
        <div class="form-actions"><button class="button" type="submit">@copy('pages.organizations.domains.add-domain')</button></div>
    </form>
    @endif
    @forelse ($domains as $domain)
        @php
            $usesDomain = function ($url) use ($domain) {
                $hostname = strtolower(rtrim(parse_url($url ?? '', PHP_URL_HOST) ?? '', '.'));

                return $hostname === $domain->hostname || str_ends_with($hostname, '.'.$domain->hostname);
            };
            $domainBindings = $sites->flatMap(fn ($site) => $site->environments->map(fn ($environment) => [
                'site' => $site, 'environment' => $environment,
                'current' => $usesDomain($environment->url), 'pending' => $usesDomain($environment->pending_url),
            ]))->filter(fn ($binding) => $binding['current'] || $binding['pending']);
            $legacyBindings = $sites->where('organization_domain_id', $domain->id);
            $domainInUse = $domainBindings->isNotEmpty() || $legacyBindings->isNotEmpty();
            $resource = $domain->cloudflareHostname;
        @endphp
        <article class="card" id="domain-{{ $domain->id }}">
            <h2>{{ $domain->hostname }}</h2>
            @if ($domainBindings->isNotEmpty())
                <dl class="definition-list">
                    @foreach ($domainBindings as $binding)
                        <dt>{{ \MM\Aeris\Support\Copy::text('pages.organizations.domains.'.($binding['current'] ? 'current-site-address' : 'pending-site-address')) }}</dt>
                        <dd><a href="{{ route($domainRoutePrefix.'.sites.show', [$organization->id, $binding['site']->id]) }}#change-site-address-{{ $binding['environment']->id }}">{{ $binding['site']->title }} · {{ ucfirst($binding['environment']->name) }}</a></dd>
                    @endforeach
                </dl>
            @elseif ($legacyBindings->isNotEmpty())
                <p>@copy('pages.organizations.domains.legacy-site-binding')
                    @foreach ($legacyBindings as $boundSite)<a href="{{ route($domainRoutePrefix.'.sites.show', [$organization->id, $boundSite->id]) }}">{{ $boundSite->title }}</a>@if (! $loop->last), @endif @endforeach
                </p>
            @elseif ($domain->cloudflareHostname)
                <p>@copy('pages.organizations.domains.prepared-not-bound')</p>
                @if ($domain->cloudflareHostname->environment)
                    @php($preparedEnvironment = $domain->cloudflareHostname->environment)
                    <p><a href="{{ route($domainRoutePrefix.'.sites.show', [$organization->id, $preparedEnvironment->site_id]) }}#change-site-address-{{ $preparedEnvironment->id }}">@copy('pages.organizations.domains.return-to-environment')</a></p>
                @endif
            @elseif ($domain->verified_at)
                <p>@copy('pages.organizations.domains.choose-address-on-site')</p>
            @endif
            @if (! $domain->verified_at)
                <h3>@copy('pages.organizations.domains.1-verify-ownership')</h3>
                <p>@copy('pages.organizations.domains.at-your-domain-s-dns-provider-add')</p>
                <div class="table-scroll"><table class="data-table">
                    <thead><tr><th scope="col">@copy('pages.organizations.domains.record-type')</th><th scope="col">@copy('pages.organizations.domains.record-name')</th><th scope="col">@copy('pages.organizations.domains.record-value')</th></tr></thead>
                    <tbody><tr><td>TXT</td><td><code>_aeris-verification.{{ $domain->hostname }}</code></td><td><code>aeris-domain-verification={{ $domain->verification_token }}</code></td></tr></tbody>
                </table></div>
                <form class="form-actions" method="post" action="{{ route($domainRoutePrefix.'.domains.verify', [$organization->id, $domain->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                    @csrf
                    <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.organizations.domains.check-ownership')</span><span class="spinner" x-cloak x-show="busy">@copy('pages.organizations.domains.checking-dns')</span></button>
                </form>
            @endif
            @if ($domain->cloudflareHostname)
                @include('aeris::integrations.cloudflare.domain-connection')
                @if ($resource->state === 'recorded' && $resource->remote_id)
                    <form class="form-actions" method="post" action="{{ route($domainRoutePrefix.'.domains.validation', [$organization->id, $domain->id]) }}">
                        @csrf <button type="submit">@copy('pages.organizations.domains.check-domain-and-certificate')</button>
                    </form>
                @endif
            @endif
            @if ($domain->verified_at)
                <details class="mt-4">
                    <summary>@copy('pages.organizations.domains.ownership-verified')</summary>
                    <p>@copy('pages.organizations.domains.ownership-verified-dns-routing-and-tls-are')</p>
                    <div class="table-scroll"><table class="data-table">
                        <thead><tr><th scope="col">@copy('pages.organizations.domains.record-type')</th><th scope="col">@copy('pages.organizations.domains.record-name')</th><th scope="col">@copy('pages.organizations.domains.record-value')</th></tr></thead>
                        <tbody><tr><td>TXT</td><td><code>_aeris-verification.{{ $domain->hostname }}</code></td><td><code>aeris-domain-verification={{ $domain->verification_token }}</code></td></tr></tbody>
                    </table></div>
                    <form class="form-actions" method="post" action="{{ route($domainRoutePrefix.'.domains.verify', [$organization->id, $domain->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                        @csrf
                        <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.organizations.domains.check-ownership')</span><span class="spinner" x-cloak x-show="busy">@copy('pages.organizations.domains.checking-dns')</span></button>
                    </form>
                </details>
            @endif
            @if ($domainInUse)
                <p class="muted">@copy('pages.organizations.domains.bound-removal-blocked')</p>
            @else
                <div class="form-actions" x-data="{ busy: false }">
                    <button class="button button-secondary" type="button" x-cloak x-on:click="$refs.confirmRemoval.showModal()">@copy('pages.organizations.domains.remove-domain')</button>
                    <x-aeris::modal x-ref="confirmRemoval" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.confirmRemoval.close()" aria-labelledby="remove-domain-heading-{{ $domain->id }}">
                        <div class="dialog-header">
                            <h3 id="remove-domain-heading-{{ $domain->id }}">@copy('pages.organizations.domains.remove') {{ $domain->hostname }}?</h3>
                            <button type="button" class="dialog-close" aria-label="@copy('pages.organizations.domains.close')" x-on:click="$refs.confirmRemoval.close()" :disabled="busy">×</button>
                        </div>
                        @include('aeris::organizations.remove-domain-form')
                    </x-aeris::modal>
                    <noscript><details><summary>@copy('pages.organizations.domains.remove-domain')</summary>@include('aeris::organizations.remove-domain-form', ['showCancel' => false])</details></noscript>
                </div>
            @endif
        </article>
    @empty
        <p>@copy('pages.organizations.domains.no-domains-added-yet')</p>
    @endforelse
@endsection
