@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('user.organization-domains.organization-domains'))
@section('content')
    @php
        $domainRoutePrefix = request()->routeIs('user.*') ? 'user.organizations' : 'organizations';
    @endphp
    <nav aria-label="@copy('user.organization-domains.breadcrumb')"><a href="{{ route($domainRoutePrefix.'.show', $organization->id) }}">{{ $organization->name }}</a> / <span aria-current="page">@copy('user.organization-domains.domains')</span></nav>
    <h1>@copy('user.organization-domains.heading') @include('aeris::guides.trigger', ['guide' => 'user.organization-domains.overview', 'title' => \MM\Aeris\Support\Copy::text('user.organization-domains.heading')])</h1>
    @if (! $automaticDomains)
        <p class="notice">@copy('user.organization-domains.custom-domains-require-a-connected-cloudflare-account')</p>
    @endif
    @if ($organization->domain_limit !== null)
        <p>@copy('user.organization-domains.domain-claims') {{ $domains->count() }} @copy('user.organization-domains.of') {{ $organization->domain_limit }}.</p>
    @endif
    @if ($automaticDomains)
    <form class="card" method="post" action="{{ route($domainRoutePrefix.'.domains.store', $organization->id) }}">
        @csrf
        <label for="hostname">@copy('user.organization-domains.domain-name')</label>
        <input id="hostname" name="hostname" value="{{ old('hostname') }}" maxlength="233" required>
        <div class="form-actions"><button class="button" type="submit">@copy('user.organization-domains.add-domain')</button></div>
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
                <dl class="site-record-details">
                    @foreach ($domainBindings as $binding)
                        <dt>{{ \MM\Aeris\Support\Copy::text('user.organization-domains.'.($binding['current'] ? 'current-site-address' : 'pending-site-address')) }}</dt>
                        <dd><a href="{{ route($domainRoutePrefix.'.sites.show', [$organization->id, $binding['site']->id]) }}#change-site-address-{{ $binding['environment']->id }}">{{ $binding['site']->title }} · {{ ucfirst($binding['environment']->name) }}</a></dd>
                    @endforeach
                </dl>
            @elseif ($legacyBindings->isNotEmpty())
                <p>@copy('user.organization-domains.legacy-site-binding')
                    @foreach ($legacyBindings as $boundSite)<a href="{{ route($domainRoutePrefix.'.sites.show', [$organization->id, $boundSite->id]) }}">{{ $boundSite->title }}</a>@if (! $loop->last), @endif @endforeach
                </p>
            @elseif ($domain->cloudflareHostname)
                <p>@copy('user.organization-domains.prepared-not-bound')</p>
                @if ($domain->cloudflareHostname->environment)
                    @php($preparedEnvironment = $domain->cloudflareHostname->environment)
                    <p><a href="{{ route($domainRoutePrefix.'.sites.show', [$organization->id, $preparedEnvironment->site_id]) }}#change-site-address-{{ $preparedEnvironment->id }}">@copy('user.organization-domains.return-to-environment')</a></p>
                @endif
            @elseif ($domain->verified_at)
                <p>@copy('user.organization-domains.choose-address-on-site')</p>
            @endif
            @if (! $domain->verified_at)
                <h3>@copy('user.organization-domains.1-verify-ownership')</h3>
                <p>@copy('user.organization-domains.at-your-domain-s-dns-provider-add')</p>
                <div class="table-scroll"><table class="site-table">
                    <thead><tr><th scope="col">@copy('user.organization-domains.record-type')</th><th scope="col">@copy('user.organization-domains.record-name')</th><th scope="col">@copy('user.organization-domains.record-value')</th></tr></thead>
                    <tbody><tr><td>TXT</td><td><code>_aeris-verification.{{ $domain->hostname }}</code></td><td><code>aeris-domain-verification={{ $domain->verification_token }}</code></td></tr></tbody>
                </table></div>
                <form class="form-actions" method="post" action="{{ route($domainRoutePrefix.'.domains.verify', [$organization->id, $domain->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                    @csrf
                    <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">@copy('user.organization-domains.check-ownership')</span><span class="spinner" x-cloak x-show="busy">@copy('user.organization-domains.checking-dns')</span></button>
                </form>
            @endif
            @if ($domain->cloudflareHostname)
                @include('aeris::components.domain-connection')
                @if ($resource->state === 'recorded' && $resource->remote_id)
                    <form class="form-actions" method="post" action="{{ route($domainRoutePrefix.'.domains.validation', [$organization->id, $domain->id]) }}">
                        @csrf <button type="submit">@copy('user.organization-domains.check-domain-and-certificate')</button>
                    </form>
                @endif
            @endif
            @if ($domain->verified_at)
                <details style="margin-top:1rem;">
                    <summary>@copy('user.organization-domains.ownership-verified')</summary>
                    <p>@copy('user.organization-domains.ownership-verified-dns-routing-and-tls-are')</p>
                    <div class="table-scroll"><table class="site-table">
                        <thead><tr><th scope="col">@copy('user.organization-domains.record-type')</th><th scope="col">@copy('user.organization-domains.record-name')</th><th scope="col">@copy('user.organization-domains.record-value')</th></tr></thead>
                        <tbody><tr><td>TXT</td><td><code>_aeris-verification.{{ $domain->hostname }}</code></td><td><code>aeris-domain-verification={{ $domain->verification_token }}</code></td></tr></tbody>
                    </table></div>
                    <form class="form-actions" method="post" action="{{ route($domainRoutePrefix.'.domains.verify', [$organization->id, $domain->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                        @csrf
                        <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">@copy('user.organization-domains.check-ownership')</span><span class="spinner" x-cloak x-show="busy">@copy('user.organization-domains.checking-dns')</span></button>
                    </form>
                </details>
            @endif
            @if ($domainInUse)
                <p class="muted">@copy('user.organization-domains.bound-removal-blocked')</p>
            @else
                <div class="form-actions" x-data="{ busy: false }">
                    <button class="button button-secondary" type="button" x-cloak x-on:click="$refs.confirmRemoval.showModal()">@copy('user.organization-domains.remove-domain')</button>
                    <x-aeris::modal class="policy-dialog" x-ref="confirmRemoval" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.confirmRemoval.close()" aria-labelledby="remove-domain-heading-{{ $domain->id }}">
                        <div class="policy-dialog-header">
                            <h3 id="remove-domain-heading-{{ $domain->id }}">@copy('user.organization-domains.remove') {{ $domain->hostname }}?</h3>
                            <button type="button" class="policy-close" aria-label="@copy('user.organization-domains.close')" x-on:click="$refs.confirmRemoval.close()" :disabled="busy">×</button>
                        </div>
                        @include('aeris::user.remove-domain-form')
                    </x-aeris::modal>
                    <noscript><details><summary>@copy('user.organization-domains.remove-domain')</summary>@include('aeris::user.remove-domain-form', ['showCancel' => false])</details></noscript>
                </div>
            @endif
        </article>
    @empty
        <p>@copy('user.organization-domains.no-domains-added-yet')</p>
    @endforelse
@endsection
