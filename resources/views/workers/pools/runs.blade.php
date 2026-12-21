@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.infrastructure-runs.title'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'pools'])
    <nav class="breadcrumb" aria-label="@copy('pages.infrastructure-runs.breadcrumb')"><a href="{{ route('infrastructure.pools.index') }}" wire:navigate>@copy('pages.worker-pools.title')</a> / <a href="{{ route('infrastructure.pools.edit', $pool) }}" wire:navigate>{{ $pool->name }}</a> / <span aria-current="page">@copy('pages.infrastructure-runs.title')</span></nav>
    <h2>@copy('pages.infrastructure-runs.title') @include('aeris::guides.trigger', ['guide' => 'workers.pools.runs', 'title' => \MM\Aeris\Support\Copy::text('pages.infrastructure-runs.guide')])</h2>
    <p class="notice">@copy('pages.infrastructure-runs.help', ['pool' => $pool->name])</p>
    @if ($profiles->isEmpty())
        <p>@copy('pages.infrastructure-runs.no-profiles')</p>
        <p><a href="{{ route('infrastructure.pools.edit', $pool) }}" wire:navigate>@copy('pages.infrastructure-runs.edit-pool')</a> · <a href="{{ route('infrastructure.profiles') }}" wire:navigate>@copy('pages.provisioning-profiles.title')</a></p>
    @elseif (! $defaultTarget && $profiles->whereNotNull('provisioning_connector_id')->isEmpty())
        <p>@copy('pages.infrastructure-runs.setup') <a href="{{ route('settings.integrations.github') }}">@copy('pages.integrations.github.title')</a></p>
    @elseif ($pool->enabled)
        <form method="POST" action="{{ route('infrastructure.runs.store', $pool) }}">
            @csrf
            @if ($defaultTarget)
                <p>@copy('pages.provisioning-profiles.connector-default'): {{ $defaultTarget['repository'] }} / {{ $defaultTarget['workflow'] }} @ {{ $defaultTarget['ref'] }} ({{ $defaultTarget['environment'] }})</p>
            @endif
            <label for="profile-id">@copy('pages.provisioning-profiles.prepare-label')</label>
            <select id="profile-id" name="profile_id" required>
                @foreach ($profiles as $entry)
                    @php($entryConnector = $connectors[$entry->provisioning_connector_id ?? 0] ?? null)
                    <option value="{{ $entry->id }}" @selected((string) old('profile_id') === (string) $entry->id)>{{ $entry->name }} — {{ $entryConnector ? $entryConnector->name.' ('.$entryConnector->repository.')' : \MM\Aeris\Support\Copy::text('pages.provisioning-profiles.connector-default') }}</option>
                @endforeach
            </select>
            <p class="field-help">@copy('pages.provisioning-profiles.prepare-help')</p>
            <label for="private_address">@copy('pages.infrastructure-runs.address')</label>
            <input name="private_address" id="private_address" value="{{ old('private_address') }}" maxlength="18" required>
            <label for="operation">@copy('pages.infrastructure-runs.operation')</label>
            <select id="operation" name="operation" required>
                @foreach (['preview', 'preflight', 'provision'] as $operation)
                    <option value="{{ $operation }}" @selected(old('operation', 'preview') === $operation)>@copy('pages.infrastructure-runs.operations.'.$operation)</option>
                @endforeach
            </select>
            <p class="field-help">@copy('pages.infrastructure-runs.operation-help')</p>
            <button type="submit">@copy('pages.infrastructure-runs.dispatch')</button>
        </form>
    @endif
    @if ($runs->isNotEmpty())
        <h3>@copy('pages.infrastructure-runs.history')</h3>
        @foreach ($runs as $run)
            <div class="card">
                <strong>@copy(($run->operation ?? 'preview') === 'provision' ? 'pages.infrastructure-runs.provision' : ($run->preflight ? 'pages.infrastructure-runs.preflight' : 'pages.infrastructure-runs.preview')) / {{ $run->status }}</strong> (@copy('pages.infrastructure-runs.github-result'))
                @if ($run->operator_failed_at ?? null)
                    <p class="notice warning"><strong>@copy('pages.infrastructure-runs.operator-failed')</strong><br>
                        @copy('pages.infrastructure-runs.failure-reason'): {{ $run->operator_failure_reason }}<br>
                        @copy('pages.infrastructure-runs.failure-by', ['id' => $run->operator_failure_by, 'time' => $run->operator_failed_at])
                    </p>
                @endif
                <p>{{ $run->created_at }} / {{ $run->profile_name ?? $run->profile }} / {{ $run->private_address }}</p>
                <code>{{ $run->id }}</code>
                @if (($run->operation ?? 'preview') === 'provision')
                    <p>@copy('pages.infrastructure-runs.progress'): @copy('pages.infrastructure-runs.phases.'.($run->provisioning_phase ?? 'waiting'))</p>
                    @if (isset($run->bundle_state))
                        <p>@copy('pages.infrastructure-runs.installer'): @copy('pages.infrastructure-runs.bundle-states.'.$run->bundle_state)@if ($run->bundle_state === 'failed' && $run->bundle_error) — {{ $run->bundle_error }}@endif</p>
                    @endif
                    @if ($worker = $workers[$run->worker_connection_id ?? 0] ?? null)
                        <p>@copy('pages.infrastructure-runs.worker'): <a href="{{ route('workers.show', $worker) }}" wire:navigate>{{ $worker->name }}</a> — @copy(app(\MM\Aeris\Workers\Services\WorkerPools::class)->ready($worker) ? 'pages.infrastructure-runs.worker-ready' : 'pages.infrastructure-runs.worker-waiting')</p>
                    @endif
                @endif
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
                    <p>@copy('pages.infrastructure-runs.version'): <code>{{ $run->ref }}</code>
                        @if ($run->commit_sha ?? null)
                            → <a href="https://github.com/{{ $run->repository }}/commit/{{ $run->commit_sha }}"><code>{{ substr($run->commit_sha, 0, 7) }}</code></a>
                        @else
                            → @copy('pages.infrastructure-runs.commit-pending')
                        @endif
                    </p>
                    <form method="POST" action="{{ route('infrastructure.runs.refresh', [$pool, $run->id]) }}">
                        @csrf
                        <button type="submit">@copy('pages.infrastructure-runs.refresh')</button>
                    </form>
                @endif
                @if ($operatorFailureAvailable && ($run->operation ?? 'preview') === 'provision' && $run->status === 'success' && ! ($run->operator_failed_at ?? null))
                    <details>
                        <summary>@copy('pages.infrastructure-runs.mark-failed')</summary>
                        <p>@copy('pages.infrastructure-runs.failure-help')</p>
                        <form method="POST" action="{{ route('infrastructure.runs.failure', [$pool, $run->id]) }}">
                            @csrf
                            <label for="failure-reason-{{ $run->id }}">@copy('pages.infrastructure-runs.failure-reason-label')</label>
                            <textarea id="failure-reason-{{ $run->id }}" name="reason" maxlength="500" required></textarea>
                            <label for="failure-confirmation-{{ $run->id }}">@copy('pages.infrastructure-runs.failure-confirm', ['id' => $run->id])</label>
                            <input id="failure-confirmation-{{ $run->id }}" name="confirmation" autocomplete="off" required>
                            <button type="submit">@copy('pages.infrastructure-runs.failure-submit')</button>
                        </form>
                    </details>
                @endif
            </div>
        @endforeach
    @endif
@endsection
