@php
    $resource = $domain->cloudflareHostname;
    $resource?->setRelation('domain', $domain);
    $domainReady = $resource?->readyForUse() ?? false;
    $validation = $resource?->validation ?? (session('cloudflare_validation.domain_id') === $domain->id ? session('cloudflare_validation.result') : null);
    $validationRecords = collect($validation['validation'] ?? [])->unique(fn ($record) => json_encode([$record['type'], $record['name'], $record['value']]))->values();
    $providerStatusLabel = fn ($status) => config('aeris-copy.user.organization-domains.provider-statuses.'.($status ?? 'not_checked'), \MM\Aeris\Support\Copy::text('user.organization-domains.provider-status-unknown'));
@endphp
@if ($resource)
    <h3>@copy('user.organization-domains.2-connect-your-domain')</h3>
    <p><span class="status {{ $domainReady ? 'status-ready' : 'status-provisioning' }}">{{ \MM\Aeris\Support\Copy::text('user.organization-domains.'.($domainReady ? 'ready-to-use' : 'not-ready')) }}</span></p>
    <p>@copy('user.organization-domains.cloudflare-setup') {{ match ($resource->state) {
        'preparing' => \MM\Aeris\Support\Copy::text('user.organization-domains.being-prepared'),
        'recorded' => \MM\Aeris\Support\Copy::text('user.organization-domains.requested'),
        default => \MM\Aeris\Support\Copy::text('user.organization-domains.setup-needs-attention'),
    } }}.</p>
    @if ($validation)
        <dl class="site-record-details">
            <dt>@copy('user.organization-domains.hostname-status')</dt><dd>{{ $providerStatusLabel($validation['status'] ?? null) }}</dd>
            <dt>@copy('user.organization-domains.certificate-status')</dt><dd>{{ $providerStatusLabel($validation['certificate'] ?? null) }}</dd>
            <dt>@copy('user.organization-domains.dns-status')</dt><dd>{{ \MM\Aeris\Support\Copy::text('user.organization-domains.'.(array_key_exists('dns_matches', $validation) ? ($validation['dns_matches'] ? 'dns-matches' : 'dns-not-matched') : 'dns-not-checked')) }}</dd>
        </dl>
    @endif
    @if ($resource->target_hostname)
        <p>@copy('user.organization-domains.add-routing-record')</p>
        <div class="table-scroll"><table class="site-table">
            <thead><tr><th scope="col">@copy('user.organization-domains.record-type')</th><th scope="col">@copy('user.organization-domains.record-name')</th><th scope="col">@copy('user.organization-domains.record-value')</th></tr></thead>
            <tbody><tr><td>CNAME</td><td><code>{{ $domain->hostname }}</code></td><td><code>{{ $resource->target_hostname }}</code></td></tr></tbody>
        </table></div>
    @endif
    @if ($validationRecords->isNotEmpty())
        <p>@copy('user.organization-domains.add-validation-records')</p>
        <div class="table-scroll"><table class="site-table">
            <thead><tr><th scope="col">@copy('user.organization-domains.record-type')</th><th scope="col">@copy('user.organization-domains.record-name')</th><th scope="col">@copy('user.organization-domains.record-value')</th></tr></thead>
            <tbody>@foreach ($validationRecords as $record)<tr><td>{{ $record['type'] }}</td><td><code>{{ $record['name'] }}</code></td><td><code>{{ $record['value'] }}</code></td></tr>@endforeach</tbody>
        </table></div>
    @elseif ($validation)
        <p>@copy('user.organization-domains.cloudflare-has-not-provided-any-additional-validation')</p>
    @endif
@endif
