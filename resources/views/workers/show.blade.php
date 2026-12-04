@extends('aeris::sites.layout')

@section('title', $worker->name)

@section('content')
    <p><a href="{{ route('workers.index') }}" wire:navigate>@copy('workers.show.a-worker-connections')</a></p>
    <h1>{{ $worker->name }}</h1>

        <article class="card">
            <h2>@copy('workers.show.text-connection-status') @include('aeris::guides.trigger', ['guide' => 'workers.show.status', 'title' => \MM\Aeris\Support\Copy::text('workers.show.text-connection-status')])</h2>
            <p>{{ $worker->url }}</p>
            <p>@copy('workers.show.p-status') <span class="status status-{{ $worker->connectionStatusClass() }}">{{ $worker->connectionStatusLabel() }}</span></p>
            <p>@copy('workers.show.p-last-checked') @include('aeris::workers.time', ['at' => $worker->checked_at]) @copy('workers.show.p-last-reachable') @include('aeris::workers.time', ['at' => $worker->last_seen_at])</p>
            <p>@copy('workers.show.p-installed-version-last-observed') {{ $worker->installed_version ?? \MM\Aeris\Support\Copy::text('workers.show.text-unknown') }}</p>
            @if ($worker->tls_expires_at)
                <p>@copy('workers.show.p-bundle') {{ $worker->source_version }} · {{ $worker->bundle_platform }} @copy('workers.show.p-certificates-expire') {{ $worker->tls_expires_at->format('j M Y') }}.</p>
                <p>@copy('workers.show.p-certificate-renewal-is-not-yet-supported-for')</p>
            @endif
            <p>@copy('workers.show.p-server') {{ $worker->server_label ?? \MM\Aeris\Support\Copy::text('workers.show.text-not-specified') }}</p>
            @if ($worker->tags) <p>@copy('workers.show.p-tags') {{ implode(', ', $worker->tags) }}</p> @endif
            <a href="{{ route('workers.edit', $worker) }}" wire:navigate>@copy('workers.show.a-edit')</a>
            <form method="post" action="{{ route('workers.check', $worker) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                @csrf
                <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">@copy('workers.show.span-test-connection-refresh-status')</span><span class="spinner" x-cloak x-show="busy">@copy('workers.show.span-testing-connection')</span></button>
            </form>
            <h2>@copy('workers.show.text-worker-updates') @include('aeris::guides.trigger', ['guide' => 'workers.show.updates', 'title' => \MM\Aeris\Support\Copy::text('workers.show.text-worker-updates')])</h2>
            <p>@if ($discovery['checked_at']) @copy('workers.show.p-checked-for-updates') @include('aeris::workers.time', ['at' => \Illuminate\Support\Carbon::parse($discovery['checked_at'])]) @else @copy('workers.show.p-never-checked-for-updates') @endif</p>
            @if (in_array($worker->update_state, ['accepted', 'running', 'uncertain'], true))
                <p>@copy('workers.show.p-update') {{ $worker->update_state }}@if ($worker->update_version): {{ $worker->update_version }}@endif@copy('workers.show.p-the-worker-may-restart') <a href="{{ route('workers.show', $worker) }}" wire:navigate>@copy('workers.show.a-reload-status')</a> @copy('workers.show.p-or-refresh-the-connection-before-retrying')</p>
            @elseif (! $worker->updates_supported)
                <p>@copy('workers.show.p-update-support-is-unknown-or-unavailable-refresh')</p>
                @if ($worker->updates_unavailable_reason)<p>{{ $worker->updates_unavailable_reason }}</p>@endif
            @elseif ($worker->installed_version === null)
                <p>@copy('workers.show.p-the-running-version-is-unknown-remote-updates')</p>
            @elseif (count($upgrades))
                <p><strong>@copy('workers.show.strong-update-available')</strong></p>
                <form method="post" action="{{ route('workers.updates.store', $worker) }}">
                    @csrf
                    <label for="version">@copy('workers.show.label-version')</label>
                    <select id="version" name="version">@foreach ($upgrades as $version)<option value="{{ $version }}">{{ $version }}</option>@endforeach</select>
                    <p>@copy('workers.show.p-the-worker-may-restart-and-temporarily-go')</p>
                    <label for="confirmation">@copy('workers.show.label-type') {{ $worker->name }} @copy('workers.show.label-to-confirm')</label>
                    <input id="confirmation" name="confirmation" required autocomplete="off">
                    <button type="submit">@copy('workers.show.button-update-worker')</button>
                </form>
            @endif
            @if ($worker->cloudflareTunnel)
                @php($tunnel = $worker->cloudflareTunnel)
                <h3>@copy('workers.show.text-cloudflare-tunnel') @include('aeris::guides.trigger', ['guide' => 'workers.show.tunnel', 'title' => \MM\Aeris\Support\Copy::text('workers.show.text-cloudflare-tunnel')])</h3>
                <p>@copy('workers.show.p-reservation') {{ $tunnel->state }} @copy('workers.show.p-account') {{ $tunnel->account_id }}</p>
                <p>@copy('workers.show.p-tunnel-name') {{ $tunnel->name }} @if ($tunnel->remote_id) @copy('workers.show.p-id') {{ $tunnel->remote_id }} @endif</p>
                @if ($tunnel->state === 'recorded' && $tunnel->remote_id)
                    <form method="post" action="{{ route('workers.cloudflare.check', $worker) }}">
                        @csrf
                        <button type="submit">@copy('workers.show.button-check-cloudflare-status')</button>
                    </form>
                @endif
                @if (config('aeris.cloudflare_provisioning_enabled') && $tunnel->state === 'recorded')
                    <form method="post" action="{{ route('workers.cloudflare.destroy', $worker) }}">
                        @csrf @method('DELETE')
                        <p>@copy('workers.show.p-deleting-a-tunnel-is-permanent-and-requires')</p>
                        <label for="delete-tunnel-{{ $worker->id }}">@copy('workers.show.label-type-the-tunnel-name-to-delete-it')</label>
                        <input id="delete-tunnel-{{ $worker->id }}" name="confirmation" required>
                        <button type="submit">@copy('workers.show.button-delete-cloudflare-tunnel')</button>
                    </form>
                @endif
                <form method="post" action="{{ route('workers.cloudflare.release', $worker) }}">
                    @csrf
                    <p>@copy('workers.show.p-release-only-after-inspecting-cloudflare-and-confirming')</p>
                    <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> @copy('workers.show.label-i-inspected-cloudflare-and-accept-responsibility-for')</label>
                    <label for="release-tunnel-{{ $worker->id }}">@copy('workers.show.label-type-the-tunnel-name-to-release-the')</label>
                    <input id="release-tunnel-{{ $worker->id }}" name="confirmation" required>
                    <button type="submit">@copy('workers.show.button-release-reservation-only')</button>
                </form>
            @elseif (config('aeris.cloudflare_provisioning_enabled'))
                <form method="post" action="{{ route('workers.cloudflare.store', $worker) }}">
                    @csrf
                    <button type="submit">@copy('workers.show.button-request-cloudflare-tunnel')</button>
                </form>
            @endif
            <div class="form-actions" x-data="{busy:false}">
                @include('aeris::guides.trigger', ['guide' => 'workers.retirement', 'title' => \MM\Aeris\Support\Copy::text('workers.retirement.title')])
                <button class="button-danger" type="button" x-on:click="$refs.removeConnection.showModal()">@copy('workers.show.button-remove-connection')</button>
                <x-aeris::modal class="confirmation-dialog" x-ref="removeConnection" aria-labelledby="remove-connection-heading" x-on:cancel="if(busy) $event.preventDefault()">
                    <div class="policy-dialog-header">
                        <h3 id="remove-connection-heading">@copy('workers.show.button-remove-connection')</h3>
                        <button type="button" class="policy-close" aria-label="@copy('common.notices.close')" x-on:click="$refs.removeConnection.close()" :disabled="busy">&times;</button>
                    </div>
                    <p>@copy('workers.show.action-remove-this-connection-no-sites-will-be')</p>
                    <form method="post" action="{{ route('workers.destroy', $worker) }}" x-on:submit="if(busy) $event.preventDefault(); else busy = true">
                        @csrf @method('DELETE')
                        <div class="policy-dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.removeConnection.close()" :disabled="busy" autofocus>@copy('common.notices.close')</button>
                            <button class="button-danger" type="submit" :disabled="busy">@copy('workers.show.button-remove-connection')</button>
                        </div>
                    </form>
                </x-aeris::modal>
            </div>
        </article>
@endsection
