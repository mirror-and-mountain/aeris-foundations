@extends('aeris::sites.layout')
@section('title', 'Cloudflare integration')
@section('content')
    <p><a href="{{ route('integrations.index') }}">Back to integrations</a></p>
    <h1>Cloudflare</h1>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div> @endif
    <p>Use an account-scoped API token with Account Cloudflare Tunnel Edit, Zone DNS Edit and Zone Read permissions. Add SSL and Certificates Edit only for user-owned Cloudflare for SaaS hostnames.</p>
    <p>Disabling the integration prevents new provider operations; it does not stop existing connectors or remove DNS. Stop managed connectors explicitly before disabling it if required.</p>
    <form class="card" method="post" action="{{ route('integrations.cloudflare.save') }}">
        @csrf @method('PUT')
        <label for="enabled">Integration</label>
        <select id="enabled" name="enabled"><option value="0">Disabled</option><option value="1" @selected(old('enabled', $integration?->enabled) == 1)>Enabled</option></select>
        <label for="account_id">Account ID</label>
        <input id="account_id" name="account_id" value="{{ old('account_id', $integration?->settings['account_id'] ?? '') }}" maxlength="32">
        <label for="zone_id">Zone ID</label>
        <input id="zone_id" name="zone_id" value="{{ old('zone_id', $integration?->settings['zone_id'] ?? '') }}" maxlength="32">
        <label for="token">API token</label>
        <input id="token" name="token" type="password" autocomplete="new-password">
        <small>Encrypted and never displayed. Leave blank to retain the saved token.</small>
        <label for="write_token">Separate write token (optional)</label>
        <input id="write_token" name="write_token" type="password" autocomplete="new-password">
        <small>Defaults to the API token when first configured. Leave blank to retain it.</small>
        <label for="base_domain">Site base domain</label>
        <input id="base_domain" name="base_domain" placeholder="sites.example.com" value="{{ old('base_domain', $integration?->settings['base_domain'] ?? '') }}">
        <label for="automatic_domains">New local and organization sites</label>
        <select id="automatic_domains" name="automatic_domains"><option value="0">Do not provision domains automatically</option><option value="1" @selected(old('automatic_domains', $integration?->settings['automatic_domains'] ?? false) == 1)>Automatically provision vanity domains</option></select>
        <small>Development: dev.theme.base-domain; staging: stage.theme.base-domain; production: theme.base-domain. Configure a tunnel for each worker before provisioning.</small>
        <button type="submit">Save integration</button>
    </form>
    <form method="post" action="{{ route('integrations.cloudflare.check') }}">@csrf<button class="button button-secondary">Test connection</button></form>
    <h2>Managed tunnels</h2>
    <p>A separate remotely managed tunnel runs on each worker. The worker must have cloudflared installed. Its connector credential is delivered over authenticated TLS and never displayed. Existing manually configured tunnels are not imported or replaced.</p>
    <form class="card" method="post" action="{{ route('integrations.cloudflare.tunnels.store') }}">
        @csrf
        <label for="worker_connection_id">Worker</label>
        <select id="worker_connection_id" name="worker_connection_id"><option value="">Default worker</option>@foreach ($workers as $worker)<option value="{{ $worker->id }}">{{ $worker->name }}</option>@endforeach</select>
        <button type="submit">Create tunnel</button>
    </form>
    @foreach ($deployments as $deployment)
        <section class="card">
            <h3>{{ $deployment->name }}</h3>
            <p>{{ $deployment->worker_key }} · {{ $deployment->state }} · {{ $deployment->tunnel_id }}</p>
            @if ($deployment->error)<p class="notice error">{{ $deployment->error }}</p>@endif
            @if (! $deployment->tunnel_id)<form method="post" action="{{ route('integrations.cloudflare.tunnels.recover', $deployment) }}">@csrf<button>Resolve uncertain creation</button></form>@endif
            @if ($deployment->tunnel_id)
                <form method="post" action="{{ route('integrations.cloudflare.tunnels.connector', $deployment) }}">@csrf<button>Start / reconcile connector</button></form>
                <form method="post" action="{{ route('integrations.cloudflare.tunnels.stop', $deployment) }}">@csrf<button class="button button-secondary">Stop managed connector</button></form>
                <h4>Portal tunnel route</h4>
                <form method="post" action="{{ route('integrations.cloudflare.routes.store', $deployment) }}">
                    @csrf
                    <input type="hidden" name="kind" value="portal">
                    <label>Portal hostname<input name="hostname" value="{{ parse_url(config('app.url'), PHP_URL_HOST) }}" required></label>
                    <label>Portal origin on this worker<input name="origin" placeholder="https://localhost:18443" required></label>
                    <label>TLS server name (optional)<input name="origin_server_name" placeholder="localhost"></label>
                    <label>CA certificate file on worker (optional)<input name="ca_pool" placeholder="/path/to/ca.crt"></label>
                    <small>TLS verification stays enabled. The origin proxy must accept the public Host header. Configuring a route does not change APP_URL or an external proxy configuration.</small>
                    <button>Add portal route</button>
                </form>
                <h4>Routes</h4>
                @forelse ($deployment->routes as $route)
                    <p>{{ $route->hostname }} → {{ $route->origin }} · {{ $route->state }}</p>
                    @if ($route->error)<p class="notice error">{{ $route->error }}</p>@endif
                    <form method="post" action="{{ route('integrations.cloudflare.routes.retry', $route) }}">@csrf<button class="button button-secondary">Reconcile route</button></form>
                    <form method="post" action="{{ route('integrations.cloudflare.routes.destroy', $route) }}">@csrf @method('DELETE')<label>Type {{ $route->hostname }} to delete this managed DNS record and route<input name="confirmation" required></label><button class="button button-danger">Delete route</button></form>
                @empty <p>No routes.</p> @endforelse
                @if ($deployment->routes->isEmpty())
                    <form method="post" action="{{ route('integrations.cloudflare.tunnels.destroy', $deployment) }}">@csrf @method('DELETE')<label>Type {{ $deployment->name }} to delete the tunnel<input name="confirmation" required></label><button class="button button-danger">Delete tunnel</button></form>
                @endif
            @endif
        </section>
    @endforeach
    <p><a href="{{ route('settings.cloudflare') }}">Cloudflare for SaaS diagnostics</a></p>
@endsection
