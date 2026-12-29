@extends('aeris::layouts.app')

@section('title', $worker->name)

@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('workers.index') }}" wire:navigate>@copy('pages.workers.show.a-worker-connections')</a> / <span aria-current="page">{{ $worker->name }}</span></nav>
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
            @if ($readyBundle)
                <p>@copy('pages.workers.show.bundle-download-ready') @copy('pages.workers.show.bundle-download-expires') @include('aeris::workers.time', ['at' => $readyBundle->expires_at]). <a href="{{ route('workers.bundle.show', $readyBundle) }}">@copy('pages.workers.show.bundle-download-link')</a></p>
            @endif
            <p>@copy('pages.workers.show.p-server') {{ $worker->server_label ?? \MM\Aeris\Support\Copy::text('pages.workers.show.text-not-specified') }}</p>
            @if ($worker->tags) <p>@copy('pages.workers.show.p-tags') {{ implode(', ', $worker->tags) }}</p> @endif
            <a href="{{ route('workers.edit', $worker) }}" wire:navigate>@copy('pages.workers.show.a-edit')</a>
            <div class="form-actions">
                <form method="post" action="{{ route('workers.check', $worker) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                    @csrf
                    <button class="button button-secondary" type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.workers.show.span-test-connection-refresh-status')</span><span class="spinner" x-cloak x-show="busy">@copy('pages.workers.show.span-testing-connection')</span></button>
                </form>
                <div x-data="{busy:false}">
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
            </div>
        </article>
        <article class="card">
            <h2>@copy('pages.workers.show.host-information')</h2>
            @if (is_array($worker->resource_status) && $worker->resource_status)
                @php($capacity = $worker->resource_status)
                <div class="table-scroll">
                    <table class="data-table">
                        <tbody>
                            @if (isset($capacity['hostname']))
                                <tr><th scope="row">@copy('pages.workers.show.hostname')</th><td>{{ $capacity['hostname'] }}<small>@copy('pages.workers.show.hostname-description')</small></td></tr>
                            @endif
                            <tr><th scope="row">@copy('pages.workers.show.worker-id')</th><td>{{ $capacity['host_id'] }}<small>@copy('pages.workers.show.worker-id-description')</small></td></tr>
                            @if (is_array($capacity['capacity'] ?? null))
                                <tr><th scope="row">@copy('pages.workers.show.host-capacity')</th><td>{{ $capacity['capacity']['cpu_millis'] }}m / {{ $capacity['capacity']['memory_mb'] }} MiB<small>@copy('pages.workers.show.host-capacity-description')</small></td></tr>
                            @endif
                            @if (is_array($capacity['overhead'] ?? null))
                                <tr><th scope="row">@copy('forms.sites.resource-plan.overhead')</th><td>{{ $capacity['overhead']['cpu_millis'] }}m / {{ $capacity['overhead']['memory_mb'] }} MiB<small>@copy('pages.workers.show.host-overhead-description')</small></td></tr>
                            @endif
                            @if ($capacity['configured'])
                                <tr><th scope="row">@copy('pages.workers.show.host-budget')</th><td>{{ $capacity['budget']['cpu_millis'] }}m / {{ $capacity['budget']['memory_mb'] }} MiB<small>@copy('pages.workers.show.host-budget-description')</small></td></tr>
                                <tr><th scope="row">@copy('pages.workers.show.host-reserved')</th><td>{{ $capacity['reserved']['cpu_millis'] }}m / {{ $capacity['reserved']['memory_mb'] }} MiB<small>@copy('pages.workers.show.host-reserved-description')</small></td></tr>
                                <tr><th scope="row">@copy('pages.workers.show.host-remaining')</th><td>{{ $capacity['remaining']['cpu_millis'] }}m / {{ $capacity['remaining']['memory_mb'] }} MiB<small>@copy('pages.workers.show.host-remaining-description')</small></td></tr>
                            @endif
                            @if (isset($capacity['environments_registered']))
                                <tr><th scope="row">@copy('pages.workers.show.host-registered')</th><td>{{ $capacity['environments_registered'] }}<small>@copy('pages.workers.show.host-registered-description')</small></td></tr>
                            @endif
                            @if (($capacity['environment_limit_supported'] ?? false) === true && isset($capacity['environment_slots_used'], $capacity['max_environments']))
                                <tr><th scope="row">@copy('pages.workers.show.host-environment-slots')</th><td>{{ $capacity['environment_slots_used'] }} / @if ($capacity['max_environments'] > 0) {{ $capacity['max_environments'] }} @else @copy('pages.workers.show.host-environment-no-limit') @endif<small>@copy('pages.workers.show.host-environment-slots-description')</small></td></tr>
                            @endif
                            @if (($capacity['environment_type_limits_supported'] ?? false) === true && isset($capacity['environment_type_limits'], $capacity['environment_type_slots_used']))
                                @foreach (['development', 'staging', 'production'] as $environment)
                                    <tr>
                                        <th scope="row">{{ \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$environment) }}</th>
                                        <td>{{ $capacity['environment_type_slots_used'][$environment] }} / @if ($capacity['environment_type_limits'][$environment] > 0) {{ $capacity['environment_type_limits'][$environment] }} @else @copy('pages.workers.show.host-environment-no-limit') @endif<small>@copy('pages.workers.show.host-environment-type-description')</small></td>
                                    </tr>
                                @endforeach
                            @endif
                            <tr><th scope="row">@copy('pages.workers.show.host-disk-quota')</th><td>@copy($capacity['disk_quota_supported'] ? 'pages.workers.show.host-quota-available' : 'pages.workers.show.host-quota-unavailable')<small>@copy('pages.workers.show.host-disk-quota-description')</small></td></tr>
                            @if ($capacity['disk_quota_supported'])
                                <tr><th scope="row">@copy('pages.workers.show.host-disk-budget')</th><td>{{ $capacity['disk_budget_mb'] }} MiB<small>@copy('pages.workers.show.host-disk-budget-description')</small></td></tr>
                                <tr><th scope="row">@copy('pages.workers.show.host-disk-reserved')</th><td>{{ $capacity['disk_reserved_mb'] }} MiB<small>@copy('pages.workers.show.host-disk-reserved-description')</small></td></tr>
                                <tr><th scope="row">@copy('pages.workers.show.host-disk-remaining')</th><td>{{ $capacity['disk_remaining_mb'] }} MiB<small>@copy('pages.workers.show.host-disk-remaining-description')</small></td></tr>
                            @endif
                        </tbody>
                    </table>
                </div>
                @if ($capacity['configured'])
                    <p class="muted">@copy('pages.workers.show.host-reservations-help')</p>
                @else
                    <p>@copy('pages.workers.show.host-unconfigured')</p>
                @endif
            @else
                <p>@copy('pages.workers.show.host-unverified')</p>
            @endif
        </article>
        <article class="card" x-data="workerUsage(@js(route('workers.usage', $worker)), @js([
            'failed' => \MM\Aeris\Support\Copy::text('pages.workers.show.usage-failed'),
            'invalid' => \MM\Aeris\Support\Copy::text('pages.workers.show.usage-invalid'),
            'not-checked' => \MM\Aeris\Support\Copy::text('pages.workers.show.usage-not-checked'),
            'unavailable' => \MM\Aeris\Support\Copy::text('pages.workers.show.usage-unavailable-row'),
        ]))">
            <div class="card-header">
                <h2>@copy('pages.workers.show.environments-title')</h2>
                <button type="button" class="button button-secondary" x-on:click="refresh()" :disabled="loading">
                    <span x-show="!loading">@copy('pages.workers.show.usage-refresh')</span>
                    <span x-cloak x-show="loading">@copy('pages.workers.show.usage-refreshing')</span>
                </button>
            </div>
            <p>@copy('pages.workers.show.environments-help')</p>
            <p class="muted">@copy('pages.workers.show.usage-description')</p>
            <p class="notice error" x-cloak x-show="error" x-text="error" role="alert"></p>
            <p class="notice success" x-cloak x-show="checked" role="status">@copy('pages.workers.show.usage-checked')</p>
            <div class="table-scroll">
                <table class="data-table">
                    <thead><tr>
                        <th scope="col">@copy('pages.workers.show.environment-site')</th>
                        <th scope="col">@copy('pages.workers.show.environment-organization')</th>
                        <th scope="col">@copy('pages.workers.show.environment-name')</th>
                        <th scope="col">@copy('pages.workers.show.environment-status')</th>
                        <th scope="col">@copy('pages.workers.show.environment-size')</th>
                        <th scope="col">@copy('pages.workers.show.environment-allocation')</th>
                        <th scope="col">@copy('pages.workers.show.environment-usage')</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($environments as $environment)
                            @php($site = $environment->site)
                            @php($totals = \MM\Aeris\Sites\Services\ResourceAllocations::valid($environment->resource_allocation, $environment->name) ? \MM\Aeris\Sites\Services\ResourcePlans::total([$environment->resource_allocation]) : null)
                            <tr>
                                <th scope="row"><a href="{{ route('organizations.sites.show', [$site->organization_id, $site->id]) }}">{{ $site->title }}</a></th>
                                <td>{{ $site->organization?->name ?? \MM\Aeris\Support\Copy::text('pages.workers.show.environment-local') }}</td>
                                <td>{{ ucfirst($environment->name) }}</td>
                                <td>{{ ucfirst($environment->statusLabel()) }}</td>
                                <td>{{ $environment->sizeLabel() }}</td>
                                <td>@if ($totals) {{ $totals['cpu_millis'] }}m / {{ $totals['memory_mb'] }} MiB @else &mdash; @endif</td>
                                <td x-text="display(@js($environment->worker_site_slug), @js($environment->name))">@copy('pages.workers.show.usage-not-checked')</td>
                            </tr>
                        @empty
                            <tr><td colspan="7">@copy('pages.workers.show.environment-empty')</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $environments->links() }}
        </article>
        <article class="card">
            <h2>@copy('pages.workers.show.text-worker-updates') @include('aeris::guides.trigger', ['guide' => 'workers.show.updates', 'title' => \MM\Aeris\Support\Copy::text('pages.workers.show.text-worker-updates')])</h2>
            <p><a href="{{ route('workers.runtime.show', $worker) }}" wire:navigate>@copy('pages.workers.runtime.title')</a></p>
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
        @php($cloudflareReadiness = app(\MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility::class)->status($worker))
        <article class="card">
            <h2>@copy('pages.workers.routing.status-heading')</h2>
            <p>@copy('pages.workers.routing.required-help')</p>
            @if ($worker->cloudflare_error)
                <p class="notice warning">{{ $worker->cloudflare_error }}</p>
            @endif
            <p><span class="status status-{{ $cloudflareReadiness['operational'] ? 'ready' : 'stopped' }}">@copy('pages.workers.routing.states.'.($cloudflareReadiness['operational'] ? 'operational' : 'not-operational'))</span>@unless ($cloudflareReadiness['operational']) {{ $cloudflareReadiness['message'] }} @endunless</p>
            <p>{{ $cloudflareReadiness['routing_message'] }}</p>
            @php($workerTunnel = \MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment::with('routes')->where('worker_connection_id', $worker->id)->first())
            @if ($workerTunnel)
                @include('aeris::integrations.cloudflare.partials.tunnel-fix', ['deployment' => $workerTunnel, 'health' => null])
            @endif
            <div class="action-bar">
                <form method="post" action="{{ route('integrations.cloudflare.workers.check', $worker) }}">
                    @csrf
                    <button type="submit" class="button-secondary">@copy('pages.integrations.cloudflare.action-test-compatibility')</button>
                </form>
                @if ($cloudflareReadiness['can_create_tunnel'])
                <form method="post" action="{{ route('integrations.cloudflare.workers.save', $worker) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="mode" value="cloudflare">
                    <button type="submit">@copy('pages.workers.routing.setup')</button>
                </form>
                @endif
            </div>
            <p><a href="{{ route('settings.integrations.cloudflare') }}">@copy('pages.integrations.cloudflare.text-cloudflare-integration')</a></p>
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
        @if ($worker->tls_identity !== null)
            @include('aeris::workers.identity-renewal')
        @endif
@endsection
