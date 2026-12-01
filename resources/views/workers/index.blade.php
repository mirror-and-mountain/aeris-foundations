@extends('aeris::sites.layout')

@section('title', 'Worker connections')

@section('content')
    <h1>Worker connections</h1>
    <p class="muted">Configure and test worker connections. Server labels and tags are operator-supplied descriptions; they do not allocate workers or enforce isolation.</p>
    <a class="button" href="{{ route('workers.create') }}" wire:navigate>Add a worker</a>

    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @forelse ($workers as $worker)
        <article class="card">
            <h2>{{ $worker->name }}</h2>
            <p>{{ $worker->url }}</p>
            <p>Server: {{ $worker->server_label ?? 'Not specified' }}</p>
            @if ($worker->tags) <p>Tags: {{ implode(', ', $worker->tags) }}</p> @endif
            <a href="{{ route('workers.edit', $worker) }}" wire:navigate>Edit</a>
            <form method="post" action="{{ route('workers.check', $worker) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                @csrf
                <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">Test connection</span><span class="spinner" x-cloak x-show="busy">Testing connection…</span></button>
            </form>
            @if ($worker->cloudflareTunnel)
                @php($tunnel = $worker->cloudflareTunnel)
                <h3>Cloudflare tunnel</h3>
                <p>Reservation: {{ $tunnel->state }} · Account: {{ $tunnel->account_id }}</p>
                <p>Tunnel name: {{ $tunnel->name }} @if ($tunnel->remote_id) · ID: {{ $tunnel->remote_id }} @endif</p>
                <p>No connector, DNS or routing is configured by this portal. A tunnel resource does not establish worker connectivity.</p>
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
    @empty
        <div class="card">No saved worker connections yet.</div>
    @endforelse
@endsection
