@extends('aeris::sites.layout')
@section('title', 'Cloudflare integration')
@section('content')
    <p><a href="{{ route('integrations.index') }}">Back to integrations</a></p>
    <h1>Cloudflare</h1>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div> @endif
    <div class="dashboard-grid">
    <div>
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
        <small>Development: dev-theme.base-domain; staging: stage-theme.base-domain; production: theme.base-domain. Aeris creates and starts a managed tunnel on the selected worker when needed. Use the zone apex as the base domain for coverage by Cloudflare's standard wildcard certificate; a subdomain base requires separate certificate coverage.</small>
        <button type="submit">Save integration</button>
    </form>
    <form method="post" action="{{ route('integrations.cloudflare.check') }}">@csrf<button class="button button-secondary">Test connection</button></form>
    </div>
    <aside class="card" aria-labelledby="cloudflare-setup-heading">
        <h2 id="cloudflare-setup-heading">Setup guide</h2>
        <ol>
            <li>In Cloudflare, select the account and website (zone) you want to use. Copy the <strong>Account ID</strong> and <strong>Zone ID</strong> from the API section of the website's Overview page into the form.</li>
            <li>In Cloudflare, create an account API token under <strong>Manage account → Account API tokens</strong>, or a custom user token under <strong>My Profile → API Tokens</strong>. Restrict it to the selected account and zone, and add:
                <ul>
                    <li>Account → Cloudflare Tunnel → Edit</li>
                    <li>Zone → DNS → Edit</li>
                    <li>Zone → Zone → Read</li>
                </ul>
                If Cloudflare Tunnel is not listed, Cloudflare also accepts <strong>Cloudflare One Connector: cloudflared → Edit</strong> or <strong>Cloudflare One Connectors → Edit</strong>. Connectivity Directory is a different permission.
                For user-owned Cloudflare for SaaS hostnames, also add <strong>Zone → SSL and Certificates → Edit</strong>.
            </li>
            <li>For customer-owned domains, enable Cloudflare for SaaS for the zone and configure its proxied fallback origin in Cloudflare. Aeris selects a custom origin for each site; matching Cloudflare Worker routes such as <code>*/*</code> can intercept requests before that origin is used. Customers must publish the supplied validation records and update their own DNS.</li>
            <li>Paste the token into <strong>API token</strong>. On first setup, leave the separate write token blank to use the same token for changes, or enter a different token with the necessary write permissions. Once saved, a blank write token keeps the existing one, even if you change the API token.</li>
            <li>Choose whether to provision vanity domains automatically. If enabled, enter a base domain within the selected zone and install cloudflared on each worker. Aeris will create and start a managed tunnel when a site needs one.</li>
            <li>Set the integration to <strong>Enabled</strong>, save it, then select <strong>Test connection</strong>. This verifies zone access; tunnel and DNS write permissions are checked when those operations run.</li>
        </ol>
        <h3>Before disabling</h3>
        <p>Disabling blocks new Cloudflare operations, but does not stop running connectors or remove DNS records. If you need a connector stopped, use <strong>Stop managed connector</strong> below before disabling the integration.</p>
    </aside>
    </div>
    <h2>Managed tunnels</h2>
    <p>A separate remotely managed tunnel runs on each worker. The worker must have cloudflared installed. Its connector credential is delivered over authenticated TLS and never displayed. Existing manually configured tunnels are not imported or replaced.</p>
    <form class="card" method="post" action="{{ route('integrations.cloudflare.tunnels.store') }}">
        @csrf
        <label for="worker_connection_id">Worker</label>
        <select id="worker_connection_id" name="worker_connection_id" required><option value="">Select a worker</option>@foreach ($workers as $worker)<option value="{{ $worker->id }}">{{ $worker->name }}</option>@endforeach</select>
        <button type="submit">Create tunnel</button>
    </form>
    @foreach ($deployments as $deployment)
        <section class="card">
            <h3>{{ $deployment->name }}</h3>
            <p>{{ $deployment->worker_key }} · {{ $deployment->state }} · {{ $deployment->tunnel_id }}</p>
            @if ($deployment->error)<p class="notice error">{{ $deployment->error }}</p>@endif
            @if (! $deployment->tunnel_id && $deployment->state === 'uncertain')<form method="post" action="{{ route('integrations.cloudflare.tunnels.recover', $deployment) }}">@csrf<button>Resolve uncertain creation</button></form>@endif
            @if ($deployment->tunnel_id && in_array($deployment->state, ['starting', 'stopping'], true))
                <form method="post" action="{{ route('integrations.cloudflare.tunnels.recover-connector', $deployment) }}">
                    @csrf
                    <p>Stop the original request and inspect the worker before recovering. Recovery reads connector status; it does not repeat the operation.</p>
                    <label>Type {{ $deployment->name }}<input name="confirmation" required></label>
                    <label><input type="checkbox" name="inspected" value="1" required> I stopped the original request and inspected the worker.</label>
                    <button>Recover inspected connector</button>
                </form>
            @endif
            @if ($deployment->state === 'deleting')
                <form method="post" action="{{ route('integrations.cloudflare.tunnels.recover-deletion', $deployment) }}">
                    @csrf
                    <p>Deletion is unconfirmed. Stop the original request and inspect Cloudflare and the worker. Recovery checks both without repeating deletion, and clears the disabled connector if the tunnel is absent.</p>
                    <label>Type {{ $deployment->name }}<input name="confirmation" required></label>
                    <label><input type="checkbox" name="inspected" value="1" required> I stopped the original request and inspected Cloudflare and the worker.</label>
                    <button>Recover inspected deletion</button>
                </form>
            @endif
            @if ($deployment->tunnel_id && in_array($deployment->state, ['configured', 'running'], true))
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
                    @if ($route->kind === 'custom')
                        <p>Manage this route through its organization's custom hostname.</p>
                    @else
                        <form method="post" action="{{ route('integrations.cloudflare.routes.retry', $route) }}">@csrf<button class="button button-secondary">Reconcile route</button></form>
                        <form method="post" action="{{ route('integrations.cloudflare.routes.destroy', $route) }}">@csrf @method('DELETE')<label>Type {{ $route->hostname }} to delete this managed DNS record and route<input name="confirmation" required></label><button class="button button-danger">Delete route</button></form>
                    @endif
                @empty <p>No routes.</p> @endforelse
                @if ($deployment->routes->isEmpty())
                    <form method="post" action="{{ route('integrations.cloudflare.tunnels.destroy', $deployment) }}">@csrf @method('DELETE')<label>Type {{ $deployment->name }} to delete the tunnel<input name="confirmation" required></label><button class="button button-danger">Delete tunnel</button></form>
                @endif
            @endif
        </section>
    @endforeach
    <p><a href="{{ route('settings.cloudflare') }}">Cloudflare for SaaS diagnostics</a></p>
@endsection
