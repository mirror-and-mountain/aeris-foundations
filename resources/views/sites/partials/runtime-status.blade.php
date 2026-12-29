<div data-runtime-status>
    @foreach ($activeRuntimeRuns as $runtimeRun)
        @php
            $runtimeEnvironment = $site->environments->firstWhere('id', $runtimeRun->site_environment_id);
            $runtimeParameters = $routeParameters + ['environment' => $runtimeRun->site_environment_id, 'run' => $runtimeRun->id];
            $runtimeBlocked = $site->emergency_stop_requested_at !== null;
        @endphp
        <section class="card" id="runtime-{{ $runtimeRun->id }}" @if (in_array($runtimeRun->state, ['reserved', 'submitted', 'queued', 'running', 'unknown'], true)) data-runtime-active @endif>
            <h2>@copy('pages.environment-runtime.operation') &mdash; {{ $runtimeEnvironment?->title }} ({{ $runtimeEnvironment?->name }})</h2>
            <dl class="definition-list">
                <dt>@copy('pages.environment-runtime.version')</dt><dd>{{ $runtimeRun->previous_version }} &rarr; {{ $runtimeRun->version }}</dd>
                <dt>@copy('pages.environment-runtime.state')</dt><dd>{{ $runtimeRun->state }}</dd>
                <dt>@copy('pages.environment-runtime.phase')</dt><dd>{{ $runtimeRun->phase }}</dd>
                @if ($runtimeRun->outcome)<dt>@copy('pages.environment-runtime.outcome')</dt><dd>{{ $runtimeRun->outcome }}</dd>@endif
            </dl>
            @if (\MM\Aeris\Support\Problems\OperationProblems::quiet($runtimeRun))<p class="muted">@copy('pages.shared.jobs.phases.retrying')</p>
            @elseif ($runtimeRun->error)<p class="notice" role="alert">{{ $runtimeRun->error }}</p>@endif
            <p>@copy('pages.environment-runtime.fenced')</p>
            <div class="dialog-actions">
                @if ($runtimeRun->state === 'reserved' && ! $runtimeBlocked)
                    <form method="post" action="{{ route($routePrefix.'.runtime.submit', $runtimeParameters) }}">@csrf<button type="submit">@copy('pages.environment-runtime.submit')</button></form>
                @endif
                @if (in_array($runtimeRun->state, ['reserved', 'cancelled'], true) && ! $runtimeBlocked)
                    <form method="post" action="{{ route($routePrefix.'.runtime.cancel', $runtimeParameters) }}">@csrf<button type="submit" class="button-secondary">@copy('pages.environment-runtime.cancel')</button></form>
                @endif
                @if (in_array($runtimeRun->state, ['submitted', 'queued', 'running', 'unknown', 'failed', 'settled'], true))
                    <form method="post" action="{{ route($routePrefix.'.runtime.check', $runtimeParameters) }}">@csrf<button type="submit" class="button-secondary">@copy('pages.environment-runtime.check')</button></form>
                @endif
                @if (in_array($runtimeRun->state, ['submitted', 'unknown'], true) && ! $runtimeBlocked)
                    <form method="post" action="{{ route($routePrefix.'.runtime.retry', $runtimeParameters) }}">@csrf<button type="submit" class="button-secondary">@copy('pages.environment-runtime.retry')</button></form>
                @endif
            </div>
            @if (in_array($runtimeRun->state, ['submitted', 'unknown'], true) && ! $runtimeBlocked)
                <p>@copy('pages.environment-runtime.retry-help')</p>
            @endif
            @if ($runtimeRun->state === 'failed' && ! $runtimeBlocked)
                <h3>@copy('pages.environment-runtime.recovery-title')</h3>
                <p>@copy('pages.environment-runtime.recovery-warning')</p>
                <form method="post" action="{{ route($routePrefix.'.runtime.recover', $runtimeParameters) }}" x-data="{busy: false}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                    @csrf
                    <label for="runtime-recovery-{{ $runtimeRun->id }}">@copy('pages.environment-runtime.confirm'): {{ $runtimeRun->worker_site_slug }}</label>
                    <input id="runtime-recovery-{{ $runtimeRun->id }}" name="confirmation" required autocomplete="off">
                    <label><input type="checkbox" name="confirmed" value="1" required> @copy('pages.environment-runtime.recovery-approve')</label>
                    <div class="form-actions"><button type="submit" :disabled="busy">@copy('pages.environment-runtime.recover')</button></div>
                </form>
            @endif
        </section>
    @endforeach
</div>
