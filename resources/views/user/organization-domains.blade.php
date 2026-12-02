@extends('aeris::sites.layout')
@section('title', 'Organization domains')
@section('content')
    @php($domainRoutePrefix = request()->routeIs('user.*') ? 'user.organizations' : 'organizations')
    <nav aria-label="Breadcrumb"><a href="{{ route($domainRoutePrefix.'.show', $organization->id) }}">{{ $organization->name }}</a> / <span aria-current="page">Domains</span></nav>
    <h1>Domains</h1>
    @if ($domainRoutePrefix === 'organizations' && auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
        <p><a href="{{ route('organizations.domain-tools', $organization->id) }}">Advanced domain recovery tools</a></p>
    @endif
    <p>Connect a domain you own to a site. You'll need access to the place where you manage your domain's DNS records.</p>
    <p class="muted">First we'll check that you own the domain. Verification does not configure DNS routing, certificates, or hosting.</p>
    @if ($organization->domain_limit !== null)
        <p>Domain claims: {{ $domains->count() }} of {{ $organization->domain_limit }}.</p>
    @endif
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <form class="card" method="post" action="{{ route($domainRoutePrefix.'.domains.store', $organization->id) }}">
        @csrf
        <label for="hostname">Domain name</label>
        <input id="hostname" name="hostname" value="{{ old('hostname') }}" maxlength="233" required>
        <small>For example, <code>www.example.com</code>. Enter just the domain name, without https:// or a path.</small>
        <button class="button" type="submit">Add domain</button>
    </form>
    @forelse ($domains as $domain)
        <article class="card">
            <h2>{{ $domain->hostname }}</h2>
            @if ($domain->verified_at)
                <p class="notice">Ownership verified. DNS routing and TLS are not configured by this step.</p>
            @else
                <h3>1. Verify ownership</h3>
                <p>At your domain's DNS provider, add a TXT record using the details below. Save it, then return here and check ownership. DNS changes can take time to appear.</p>
            @endif
            @if ($domain->verified_at)<details><summary>Show ownership verification record</summary>@endif
            <p>TXT record name: <code>_aeris-verification.{{ $domain->hostname }}</code><br>
                Value: <code>aeris-domain-verification={{ $domain->verification_token }}</code></p>
            <p class="muted">Some DNS providers add the domain name for you. Check their instructions if the name appears twice.</p>
            <form method="post" action="{{ route($domainRoutePrefix.'.domains.verify', [$organization->id, $domain->id]) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                @csrf
                <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">Check ownership</span><span class="spinner" x-cloak x-show="busy">Checking DNS…</span></button>
            </form>
            @if ($domain->verified_at)</details>@endif
            @if ($domain->cloudflareHostname)
                @php($resource = $domain->cloudflareHostname)
                <h3>2. Connect your domain</h3>
                <p>Cloudflare setup: {{ match ($resource->state) {
                    'preparing' => 'being prepared',
                    'recorded' => 'requested',
                    default => 'needs attention ('.$resource->state.')',
                } }}.</p>
                @if ($resource->state === 'preparing' && $resource->site_environment_id)
                    <p>Setup has not finished. Retry this step to continue preparing the connection.</p>
                    <form method="post" action="{{ route($domainRoutePrefix.'.domains.prepare', [$organization->id, $domain->id]) }}">
                        @csrf
                        <input type="hidden" name="site_environment_id" value="{{ $resource->site_environment_id }}">
                        <button type="submit">Continue domain setup</button>
                    </form>
                @endif
                @if ($resource->target_hostname)
                    <ol>
                        <li>At your DNS provider, add a <strong>CNAME</strong> record for <code>{{ $domain->hostname }}</code> pointing to <code>{{ $resource->target_hostname }}</code>.</li>
                        <li>If your DNS is also managed by Cloudflare, choose <strong>DNS only</strong> unless you have configured Cloudflare-to-Cloudflare proxying. For a root domain, your provider must support CNAME flattening or an ALIAS record.</li>
                        <li>Check validation below and add any extra records Cloudflare requests. Wait for the hostname and certificate to become active, then check that the public address reaches your site.</li>
                        <li>Once the address works, open the site and confirm the WordPress address change. Checking Cloudflare status alone does not confirm that public routing works.</li>
                    </ol>
                    @if ($resource->environment)
                        <p><a href="{{ route($domainRoutePrefix.'.sites.show', [$organization->id, $resource->environment->site_id]) }}">Open the site to confirm a WordPress address change</a></p>
                    @endif
                @endif
                @if ($resource->state === 'recorded' && $resource->remote_id)
                    <form method="post" action="{{ route($domainRoutePrefix.'.domains.validation', [$organization->id, $domain->id]) }}">
                        @csrf <button type="submit">Check domain and certificate</button>
                    </form>
                    @if (session('cloudflare_validation.domain_id') === $domain->id)
                        @php($validation = session('cloudflare_validation.result'))
                        <p>Hostname: {{ $validation['status'] }} · Certificate: {{ $validation['certificate'] }}</p>
                        @forelse ($validation['validation'] as $record)
                            <p>{{ $record['type'] }} name: <code>{{ $record['name'] }}</code><br>Value: <code>{{ $record['value'] }}</code></p>
                        @empty
                            <p>Cloudflare has not provided any additional validation records. Check again later if the hostname or certificate is not active.</p>
                        @endforelse
                    @endif
                @endif
                <p class="muted">To remove this domain, contact a portal administrator to disconnect its Cloudflare resource first. Removing it here does not remove records at your DNS provider.</p>
            @else
                @if ($automaticDomains && $domain->verified_at)
                    <form method="post" action="{{ route($domainRoutePrefix.'.domains.prepare', [$organization->id, $domain->id]) }}">
                        @csrf
                        <h3>2. Choose a site</h3>
                        <p>Choose the site and environment this domain should connect to. You'll receive DNS instructions after setup is requested.</p>
                        <label for="environment-{{ $domain->id }}">Site environment</label>
                        <select id="environment-{{ $domain->id }}" name="site_environment_id" required>
                            <option value="">Select an environment with a vanity domain</option>
                            @foreach ($sites as $site)
                                @foreach ($site->environments as $environment)
                                    @if ($environment->status === 'ready' && $environment->worker_claim_confirmed)
                                        <option value="{{ $environment->id }}">{{ $site->title }} · {{ ucfirst($environment->name) }}</option>
                                    @endif
                                @endforeach
                            @endforeach
                        </select>
                        <button type="submit">Connect domain</button>
                    </form>
                @elseif ($domain->verified_at)
                    <p>Automatic domain connections are not enabled. Contact your portal administrator about routing this domain to a site.</p>
                @endif
                <div x-data>
                    <button class="button button-secondary" type="button" x-cloak x-on:click="$refs.confirmRemoval.showModal()">Remove domain</button>
                    <dialog class="policy-dialog" x-ref="confirmRemoval" x-on:keydown.escape.stop="$refs.confirmRemoval.close()" aria-labelledby="remove-domain-heading-{{ $domain->id }}">
                        <div class="policy-dialog-header">
                            <h3 id="remove-domain-heading-{{ $domain->id }}">Remove {{ $domain->hostname }}?</h3>
                            <form method="dialog"><button class="policy-close" aria-label="Close">×</button></form>
                        </div>
                        @include('aeris::user.remove-domain-form')
                        <form method="dialog"><button class="button button-secondary" autofocus>Cancel</button></form>
                    </dialog>
                    <noscript><details><summary>Remove domain</summary>@include('aeris::user.remove-domain-form')</details></noscript>
                </div>
            @endif
        </article>
    @empty
        <p>No domains added yet.</p>
    @endforelse
@endsection
