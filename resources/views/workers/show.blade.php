@extends('aeris::sites.layout')

@section('title', $worker->name)

@section('content')
    <p><a href="{{ route('workers.index') }}" wire:navigate>Worker connections</a></p>
    <h1>{{ $worker->name }}</h1>

    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
        <article class="card">
            <p>{{ $worker->url }}</p>
            <p>Status: <span class="status status-{{ $worker->connectionStatusClass() }}">{{ $worker->connectionStatusLabel() }}</span></p>
            <p>Last checked: @include('aeris::workers.time', ['at' => $worker->checked_at]) · Last reachable: @include('aeris::workers.time', ['at' => $worker->last_seen_at])</p>
            <p>Installed version (last observed): {{ $worker->installed_version ?? 'Unknown' }}</p>
            @if ($worker->connection_error)<p class="notice error">{{ $worker->connection_error }}</p>@endif
            @if ($worker->tls_expires_at)
                <p>Bundle: {{ $worker->source_version }} · {{ $worker->bundle_platform }} · Certificates expire {{ $worker->tls_expires_at->format('j M Y') }}.</p>
                <p>Re-pair before expiry by building a new worker bundle and securely reinstalling its credentials. Reassign environments and organization/tunnel bindings explicitly before removing the old connection; never disable TLS verification.</p>
            @endif
            <p>Server: {{ $worker->server_label ?? 'Not specified' }}</p>
            @if ($worker->tags) <p>Tags: {{ implode(', ', $worker->tags) }}</p> @endif
            <a href="{{ route('workers.edit', $worker) }}" wire:navigate>Edit</a>
            <form method="post" action="{{ route('workers.check', $worker) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                @csrf
                <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">Test connection / refresh status</span><span class="spinner" x-cloak x-show="busy">Testing connection…</span></button>
            </form>
            <h2>Worker updates</h2>
            <p>Update state: <span class="status status-{{ $worker->updateStatusClass() }}">{{ $worker->update_state }}</span> @if ($worker->update_version) · Target: {{ $worker->update_version }} @endif</p>
            <p>Update status checked: @include('aeris::workers.time', ['at' => $worker->update_checked_at])</p>
            <p>Background monitoring also verifies update outcomes. <a href="{{ route('workers.show', $worker) }}" wire:navigate>Reload recorded status</a> without triggering another worker check.</p>
            @if ($worker->update_error)<p class="notice error">{{ $worker->update_error }}</p>@endif
            <p>GitHub tags checked: @include('aeris::workers.time', ['at' => $discovery['checked_at'] ? \Illuminate\Support\Carbon::parse($discovery['checked_at']) : null]). Discovery is cached; only newer tags appropriate for this worker's release channel are offered.</p>
            @if ($discovery['error'])<p class="notice error">{{ $discovery['error'] }}</p>@endif
            @if (! $worker->updates_supported)
                <p>Update support is unknown or unavailable. Refresh status; older workers may require a manual upgrade.</p>
                @if ($worker->updates_unavailable_reason)<p>{{ $worker->updates_unavailable_reason }}</p>@endif
            @elseif ($worker->installed_version === null)
                <p>The running version is unknown; remote updates are disabled.</p>
            @elseif (in_array($worker->update_state, ['accepted', 'running', 'uncertain']))
                <p>The update is active or unconfirmed. The worker may go offline while restarting. Refresh status to confirm its running version and final outcome; do not retry blindly.</p>
            @elseif (count($upgrades))
                <form method="post" action="{{ route('workers.updates.store', $worker) }}">
                    @csrf
                    <label for="version">Newer GitHub worker version</label>
                    <select id="version" name="version">@foreach ($upgrades as $version)<option value="{{ $version }}">{{ $version }}</option>@endforeach</select>
                    <p>This changes the worker binary and may interrupt its API during restart. A 202 response is acceptance only, not success. Ensure worker-side prerequisites and backups are in place.</p>
                    <label for="confirmation">Type {{ $worker->name }} to confirm this remote update</label>
                    <input id="confirmation" name="confirmation" required autocomplete="off">
                    <button type="submit">Request remote update</button>
                </form>
            @else
                <p>No newer eligible version found in the cached GitHub tag snapshot.</p>
            @endif
            @if ($worker->cloudflareTunnel)
                @php($tunnel = $worker->cloudflareTunnel)
                <h3>Cloudflare tunnel</h3>
                <p>Reservation: {{ $tunnel->state }} · Account: {{ $tunnel->account_id }}</p>
                <p>Tunnel name: {{ $tunnel->name }} @if ($tunnel->remote_id) · ID: {{ $tunnel->remote_id }} @endif</p>
                <p>This reservation alone does not configure a connector, DNS or routing and does not establish worker connectivity. Automatically managed site tunnels are shown in the Cloudflare integration.</p>
                @if ($tunnel->state === 'recorded' && $tunnel->remote_id)
                    <form method="post" action="{{ route('workers.cloudflare.check', $worker) }}">
                        @csrf
                        <button type="submit">Check Cloudflare status</button>
                    </form>
                @endif
                @if (config('aeris.cloudflare_provisioning_enabled') && $tunnel->state === 'recorded')
                    <form method="post" action="{{ route('workers.cloudflare.destroy', $worker) }}">
                        @csrf @method('DELETE')
                        <p>Deleting a tunnel is permanent and requires all its connectors to be disconnected.</p>
                        <label for="delete-tunnel-{{ $worker->id }}">Type the tunnel name to delete it</label>
                        <input id="delete-tunnel-{{ $worker->id }}" name="confirmation" required>
                        <button type="submit">Delete Cloudflare tunnel</button>
                    </form>
                @endif
                <form method="post" action="{{ route('workers.cloudflare.release', $worker) }}">
                    @csrf
                    <p>Release only after inspecting Cloudflare and confirming no request is still running. This does not change Cloudflare, connectors or DNS.</p>
                    <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> I inspected Cloudflare and accept responsibility for any remaining tunnel.</label>
                    <label for="release-tunnel-{{ $worker->id }}">Type the tunnel name to release the reservation</label>
                    <input id="release-tunnel-{{ $worker->id }}" name="confirmation" required>
                    <button type="submit">Release reservation only</button>
                </form>
            @elseif (config('aeris.cloudflare_provisioning_enabled'))
                <form method="post" action="{{ route('workers.cloudflare.store', $worker) }}">
                    @csrf
                    <button type="submit">Request Cloudflare tunnel</button>
                </form>
            @endif
            <form method="post" action="{{ route('workers.destroy', $worker) }}" onsubmit="return confirm('Remove this connection? No sites will be changed.')">
                @csrf
                @method('DELETE')
                <button class="button" type="submit">Remove connection</button>
            </form>
        </article>
@endsection
