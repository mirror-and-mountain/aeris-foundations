@extends('aeris::layouts.app')

@section('title', $worker->name)

@section('content')
    <p><a href="{{ route('workers.index') }}" wire:navigate>@copy('pages.workers.show.a-worker-connections')</a></p>
    <h1>{{ $worker->name }}</h1>

        <article class="card">
            <h2>@copy('pages.workers.show.text-connection-status') @include('aeris::guides.trigger', ['guide' => 'workers.show.status', 'title' => \MM\Aeris\Support\Copy::text('pages.workers.show.text-connection-status')])</h2>
            <p>{{ $worker->url }}</p>
            <p>@copy('pages.workers.show.p-status') <span class="status status-{{ $worker->connectionStatusClass() }}">{{ $worker->connectionStatusLabel() }}</span></p>
            <p>@copy('pages.workers.show.p-last-checked') @include('aeris::workers.time', ['at' => $worker->checked_at]) @copy('pages.workers.show.p-last-reachable') @include('aeris::workers.time', ['at' => $worker->last_seen_at])</p>
            <p>@copy('pages.workers.show.p-installed-version-last-observed') {{ $worker->installed_version ?? \MM\Aeris\Support\Copy::text('pages.workers.show.text-unknown') }}</p>
            @if ($worker->tls_expires_at)
                <p>@copy('pages.workers.show.p-bundle') {{ $worker->source_version }} · {{ $worker->bundle_platform }} @copy('pages.workers.show.p-certificates-expire') {{ $worker->tls_expires_at->format('j M Y') }}.</p>
            @endif
            <p>@copy('pages.workers.show.p-server') {{ $worker->server_label ?? \MM\Aeris\Support\Copy::text('pages.workers.show.text-not-specified') }}</p>
            @if ($worker->tags) <p>@copy('pages.workers.show.p-tags') {{ implode(', ', $worker->tags) }}</p> @endif
            <a href="{{ route('workers.edit', $worker) }}" wire:navigate>@copy('pages.workers.show.a-edit')</a>
            <form method="post" action="{{ route('workers.check', $worker) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                @csrf
                <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.workers.show.span-test-connection-refresh-status')</span><span class="spinner" x-cloak x-show="busy">@copy('pages.workers.show.span-testing-connection')</span></button>
            </form>
        </article>
        <article class="card">
            <h2>@copy('pages.workers.show.host-information')</h2>
            @if (is_array($worker->resource_status) && $worker->resource_status)
                @php($capacity = $worker->resource_status)
                @if (isset($capacity['hostname']))
                    <p>@copy('pages.workers.show.hostname'): {{ $capacity['hostname'] }}</p>
                    <p>@copy('pages.workers.show.hostname-help')</p>
                @endif
                <p>@copy('pages.workers.show.worker-id'): {{ $capacity['host_id'] }}.</p>
                @if ($capacity['configured'])
                    <p>Budget: {{ $capacity['budget']['cpu_millis'] }} millicores, {{ $capacity['budget']['memory_mb'] }} MiB.
                        Remaining: {{ $capacity['remaining']['cpu_millis'] }} millicores, {{ $capacity['remaining']['memory_mb'] }} MiB.</p>
                @else
                    <p>Capacity is not configured or could not be verified; placement is disabled.</p>
                @endif
                @if (isset($capacity['environments_registered']))
                    <p>Registered environments: {{ $capacity['environments_registered'] }} (including stopped and failed environments).</p>
                @endif
                @if (array_key_exists('environment_limit', $capacity))
                    <p>Environment limit: {{ $capacity['environment_limit'] ?? 'Unlimited' }}.
                        @if ($capacity['environment_limit'] !== null) Remaining: {{ $capacity['environments_remaining'] }}. @endif
                    </p>
                    <form method="post" action="{{ route('workers.environment-limit', $worker) }}">
                        @csrf @method('PUT')
                        <label for="environment-limit">Maximum registered environments</label>
                        <input id="environment-limit" type="number" name="limit" min="1" max="100000" value="{{ old('limit', $capacity['environment_limit']) }}">
                        <p>Leave blank for no limit. Existing environments are not removed if the limit is lowered. CPU, memory and disk limits still apply.</p>
                        <button type="submit">Save environment limit</button>
                    </form>
                @endif
                @if (isset($capacity['site_limit'], $capacity['sites_reserved'], $capacity['legacy_sites']))
                    <p>@copy('forms.sites.resource-plan.slots'): {{ $capacity['sites_reserved'] }} / {{ $capacity['site_limit'] }}.
                        @copy('forms.sites.resource-plan.legacy'): {{ $capacity['legacy_sites'] }}.</p>
                    <p>@copy('pages.workers.show.site-slots-description')</p>
                @endif
                @if (is_array($capacity['overhead'] ?? null))
                    <p>@copy('forms.sites.resource-plan.overhead'): {{ $capacity['overhead']['cpu_millis'] }} millicores / {{ $capacity['overhead']['memory_mb'] }} MiB.</p>
                @endif
                <p>Disk quota: {{ $capacity['disk_quota_supported'] ? 'available' : 'unavailable' }}.
                    @if ($capacity['disk_quota_supported']) Budget: {{ $capacity['disk_budget_mb'] }} MiB; remaining: {{ $capacity['disk_remaining_mb'] }} MiB. @endif
                    Status was last checked with the connection.</p>
            @else
                <p>Host capacity has not been verified. Refresh the worker connection before placement.</p>
            @endif
        </article>
        <article class="card">
            <h2>@copy('pages.workers.show.text-worker-updates') @include('aeris::guides.trigger', ['guide' => 'workers.show.updates', 'title' => \MM\Aeris\Support\Copy::text('pages.workers.show.text-worker-updates')])</h2>
            <p>@if ($discovery['checked_at']) @copy('pages.workers.show.p-checked-for-updates') @include('aeris::workers.time', ['at' => \Illuminate\Support\Carbon::parse($discovery['checked_at'])]) @else @copy('pages.workers.show.p-never-checked-for-updates') @endif</p>
            @if (in_array($worker->update_state, ['accepted', 'running', 'uncertain'], true))
                <p>@copy('pages.workers.show.p-update') {{ $worker->update_state }}@if ($worker->update_version): {{ $worker->update_version }}@endif@copy('pages.workers.show.p-the-worker-may-restart') <a href="{{ route('workers.show', $worker) }}" wire:navigate>@copy('pages.workers.show.a-reload-status')</a> @copy('pages.workers.show.p-or-refresh-the-connection-before-retrying')</p>
            @elseif (! $worker->updates_supported)
                <p>@copy('pages.workers.show.p-update-support-is-unknown-or-unavailable-refresh')</p>
                @if ($worker->updates_unavailable_reason && ! in_array($worker->updates_unavailable_reason, [
                    'remote updates are available only in an installed worker service',
                    'Remote updates are available only in an installed worker service',
                    'Updates from the portal require a managed worker installation. Development workers running directly from source are updated from their source checkout.',
                ], true))
                    <p>{{ $worker->updates_unavailable_reason }}</p>
                @endif
            @elseif ($worker->installed_version === null)
                <p>@copy('pages.workers.show.p-the-running-version-is-unknown-remote-updates')</p>
            @elseif (count($upgrades))
                <p><strong>@copy('pages.workers.show.strong-update-available')</strong></p>
                <form method="post" action="{{ route('workers.updates.store', $worker) }}">
                    @csrf
                    <label for="version">@copy('pages.workers.show.label-version')</label>
                    <select id="version" name="version">@foreach ($upgrades as $version)<option value="{{ $version }}">{{ $version }}</option>@endforeach</select>
                    <p>@copy('pages.workers.show.p-the-worker-may-restart-and-temporarily-go')</p>
                    <label for="confirmation">@copy('pages.workers.show.label-type') {{ $worker->name }} @copy('pages.workers.show.label-to-confirm')</label>
                    <input id="confirmation" name="confirmation" required autocomplete="off">
                    <button type="submit">@copy('pages.workers.show.button-update-worker')</button>
                </form>
            @endif
        </article>
        @if ($worker->cloudflareTunnel || config('aeris.cloudflare_provisioning_enabled'))
        <article class="card">
            <h2>@copy('pages.workers.show.text-cloudflare-tunnel') @include('aeris::guides.trigger', ['guide' => 'workers.show.tunnel', 'title' => \MM\Aeris\Support\Copy::text('pages.workers.show.text-cloudflare-tunnel')])</h2>
            @if ($worker->cloudflareTunnel)
                @php($tunnel = $worker->cloudflareTunnel)
                <p>@copy('pages.workers.show.p-reservation') {{ $tunnel->state }} @copy('pages.workers.show.p-account') {{ $tunnel->account_id }}</p>
                <p>@copy('pages.workers.show.p-tunnel-name') {{ $tunnel->name }} @if ($tunnel->remote_id) @copy('pages.workers.show.p-id') {{ $tunnel->remote_id }} @endif</p>
                @if ($tunnel->state === 'recorded' && $tunnel->remote_id)
                    <form method="post" action="{{ route('workers.cloudflare.check', $worker) }}">
                        @csrf
                        <button type="submit">@copy('pages.workers.show.button-check-cloudflare-status')</button>
                    </form>
                @endif
                @if (config('aeris.cloudflare_provisioning_enabled') && $tunnel->state === 'recorded')
                    <form method="post" action="{{ route('workers.cloudflare.destroy', $worker) }}">
                        @csrf @method('DELETE')
                        <p>@copy('pages.workers.show.p-deleting-a-tunnel-is-permanent-and-requires')</p>
                        <label for="delete-tunnel-{{ $worker->id }}">@copy('pages.workers.show.label-type-the-tunnel-name-to-delete-it')</label>
                        <input id="delete-tunnel-{{ $worker->id }}" name="confirmation" required>
                        <button type="submit">@copy('pages.workers.show.button-delete-cloudflare-tunnel')</button>
                    </form>
                @endif
                <form method="post" action="{{ route('workers.cloudflare.release', $worker) }}">
                    @csrf
                    <p>@copy('pages.workers.show.p-release-only-after-inspecting-cloudflare-and-confirming')</p>
                    <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> @copy('pages.workers.show.label-i-inspected-cloudflare-and-accept-responsibility-for')</label>
                    <label for="release-tunnel-{{ $worker->id }}">@copy('pages.workers.show.label-type-the-tunnel-name-to-release-the')</label>
                    <input id="release-tunnel-{{ $worker->id }}" name="confirmation" required>
                    <button type="submit">@copy('pages.workers.show.button-release-reservation-only')</button>
                </form>
            @elseif (config('aeris.cloudflare_provisioning_enabled'))
                <form method="post" action="{{ route('workers.cloudflare.store', $worker) }}">
                    @csrf
                    <button type="submit">@copy('pages.workers.show.button-request-cloudflare-tunnel')</button>
                </form>
            @endif
        </article>
        @endif
        <article class="card">
            <div class="form-actions" x-data="{busy:false}">
                <button class="button-danger" type="button" x-on:click="$refs.removeConnection.showModal()">@copy('pages.workers.show.button-remove-connection')</button>
                @include('aeris::guides.trigger', ['guide' => 'workers.retirement', 'title' => \MM\Aeris\Support\Copy::text('pages.workers.retirement.title')])
                <x-aeris::modal class="dialog-sm" x-ref="removeConnection" aria-labelledby="remove-connection-heading" x-on:cancel="if(busy) $event.preventDefault()">
                    <div class="dialog-header">
                        <h3 id="remove-connection-heading">@copy('pages.workers.show.button-remove-connection')</h3>
                        <button type="button" class="dialog-close" aria-label="@copy('pages.shared.notices.close')" x-on:click="$refs.removeConnection.close()" :disabled="busy">&times;</button>
                    </div>
                    <p>@copy('pages.workers.show.action-remove-this-connection-no-sites-will-be')</p>
                    <form method="post" action="{{ route('workers.destroy', $worker) }}" x-on:submit="if(busy) $event.preventDefault(); else busy = true">
                        @csrf @method('DELETE')
                        <div class="dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.removeConnection.close()" :disabled="busy" autofocus>@copy('pages.shared.notices.close')</button>
                            <button class="button-danger" type="submit" :disabled="busy">@copy('pages.workers.show.button-remove-connection')</button>
                        </div>
                    </form>
                </x-aeris::modal>
            </div>
        </article>
        @if ($worker->tls_identity !== null)
            @include('aeris::workers.identity-renewal')
        @endif
@endsection
