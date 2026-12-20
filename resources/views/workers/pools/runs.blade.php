@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.infrastructure-runs.title'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'pools'])
    <h2>@copy('pages.infrastructure-runs.title')</h2>
    <p class="notice">@copy('pages.infrastructure-runs.help', ['pool' => $pool->name])</p>
    <details>
        <summary>@copy('pages.infrastructure-runs.katapult-scopes-title')</summary>
        <p>@copy('pages.infrastructure-runs.katapult-scopes-read')</p>
        <ul>
            <li><a href="https://docs.katapult.io/docs/api/core/get-organization-virtual-networks"><code>virtual_networks:read</code></a></li>
            <li><a href="https://docs.katapult.io/docs/api/core/get-organization-security-groups"><code>security_groups:read</code></a></li>
            <li><a href="https://docs.katapult.io/docs/api/core/get-virtual-machine-packages"><code>virtual_machine_packages:read</code></a></li>
            <li><a href="https://docs.katapult.io/docs/api/core/get-disk-template-versions"><code>disk_templates:read</code></a></li>
        </ul>
        <p>@copy('pages.infrastructure-runs.katapult-scopes-create') <a href="https://docs.katapult.io/docs/api/core/post-organization-virtual-machines-build-from-spec"><code>virtual_machines</code></a>.</p>
        <p>@copy('pages.infrastructure-runs.katapult-scopes-ssh')</p>
    </details>
    @if (! $defaultTarget && $profiles->whereNotNull('provisioning_connector_id')->isEmpty())
        <p>@copy('pages.infrastructure-runs.setup') <a href="{{ route('settings.integrations.github') }}">@copy('pages.integrations.github.title')</a></p>
    @elseif ($pool->enabled)
        <form method="POST" action="{{ route('infrastructure.runs.store', $pool) }}" x-data="{profileId: @js((string) old('profile_id', ''))}">
            @csrf
            @if ($defaultTarget)
                <p>@copy('pages.provisioning-profiles.connector-default'): {{ $defaultTarget['repository'] }} / {{ $defaultTarget['workflow'] }} @ {{ $defaultTarget['ref'] }} ({{ $defaultTarget['environment'] }})</p>
            @endif
            @if ($profiles->isNotEmpty())
                <label for="profile-id">@copy('pages.provisioning-profiles.prepare-label')</label>
                <select id="profile-id" name="profile_id" x-model="profileId">
                    <option value="">@copy('pages.provisioning-profiles.legacy')</option>
                    @foreach ($profiles as $entry)
                        @php($entryConnector = $connectors[$entry->provisioning_connector_id ?? 0] ?? null)
                        <option value="{{ $entry->id }}">{{ $entry->name }} — {{ $entryConnector ? $entryConnector->name.' ('.$entryConnector->repository.')' : \MM\Aeris\Support\Copy::text('pages.provisioning-profiles.connector-default') }}</option>
                    @endforeach
                </select>
                <p class="field-help">@copy('pages.provisioning-profiles.prepare-help')</p>
            @endif
            <div x-show="!profileId">
                <label for="profile">@copy('pages.infrastructure-runs.profile')</label>
                <input name="profile" id="profile" value="{{ old('profile', $profile) }}" maxlength="64" :disabled="!!profileId" :required="!profileId">
            </div>
            <label for="private_address">@copy('pages.infrastructure-runs.address')</label>
            <input name="private_address" id="private_address" value="{{ old('private_address') }}" maxlength="18" required>
            <input type="hidden" name="preflight" value="0">
            <label class="checkbox-label"><input type="checkbox" name="preflight" value="1" @checked(old('preflight'))> @copy('pages.infrastructure-runs.check')</label>
            <button type="submit">@copy('pages.infrastructure-runs.dispatch')</button>
        </form>
    @endif
    @if ($runs->isNotEmpty())
        <h3>@copy('pages.infrastructure-runs.history')</h3>
        @foreach ($runs as $run)
            <div class="card">
                <strong>@copy(($run->operation ?? 'preview') === 'provision' ? 'pages.infrastructure-runs.provision' : ($run->preflight ? 'pages.infrastructure-runs.preflight' : 'pages.infrastructure-runs.preview')) / {{ $run->status }}</strong>
                <p>{{ $run->created_at }} / {{ $run->profile_name ?? $run->profile }} / {{ $run->private_address }}</p>
                <code>{{ $run->id }}</code>
                @if (($events[$run->id] ?? collect())->isNotEmpty())
                    <details>
                        <summary>@copy('pages.infrastructure-runs.events')</summary>
                        <p>@copy('pages.infrastructure-runs.events-help')</p>
                        <ul>
                            @foreach ($events[$run->id] as $event)
                                <li>{{ $event->created_at }} / {{ $event->phase }} / <code>{{ $event->id }}</code></li>
                            @endforeach
                        </ul>
                    </details>
                @endif
                @if ($run->profile_payload ?? null)
                    <details>
                        <summary>@copy('pages.provisioning-profiles.snapshot')</summary>
                        <p>@copy('pages.provisioning-profiles.package'): {{ $run->provider_package_id }}</p>
                        <pre class="overflow-x-auto whitespace-pre-wrap [overflow-wrap:anywhere]">{{ $run->profile_payload }}</pre>
                        @if ($run->release_snapshot ?? null)
                            <h4>@copy('pages.provisioning-profiles.releases')</h4>
                            <p>@copy('pages.provisioning-profiles.release-snapshot-help')</p>
                            <pre class="overflow-x-auto whitespace-pre-wrap [overflow-wrap:anywhere]">{{ $run->release_snapshot }}</pre>
                        @endif
                        @if ($run->installation_policy ?? null)
                            <h4>@copy('pages.provisioning-profiles.installation-policy')</h4>
                            <p>@copy('pages.provisioning-profiles.installation-policy-help')</p>
                            <pre class="overflow-x-auto whitespace-pre-wrap [overflow-wrap:anywhere]">{{ $run->installation_policy }}</pre>
                        @endif
                    </details>
                @endif
                @if ($run->run_id)
                    <a href="https://github.com/{{ $run->repository }}/actions/runs/{{ $run->run_id }}">{{ $run->repository }} #{{ $run->run_id }}</a>
                    <form method="POST" action="{{ route('infrastructure.runs.refresh', [$pool, $run->id]) }}">
                        @csrf
                        <button type="submit">@copy('pages.infrastructure-runs.refresh')</button>
                    </form>
                @endif
            </div>
        @endforeach
    @endif
@endsection
