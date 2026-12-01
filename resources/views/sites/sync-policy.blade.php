<section class="card">
    <h2>Managed synchronization policy</h2>
    <p>Policies apply across this site's environments. Forward defaults select only the theme. Tables, options, plugins, uploads and other files require explicit selection. Saving configuration never copies site data or enables disabled SSH.</p>
    @if ($site->sync_error)<p class="notice error">{{ $site->sync_error }}</p>@endif
    @if ($site->sync_applied_at)<p>Configuration last applied {{ $site->sync_applied_at->toDateTimeString() }}.</p>@endif
    @if ($canManageSites)
        @php($policyError = session('sync_policy_error') ?: ($errors->first('sync_templates') ?: (old('sync_templates') !== null ? 'The policy could not be applied. Review the rules and try again.' : null)))
        <form method="post" action="{{ route($routePrefix.'.sync', $routeParameters) }}" x-data="syncPolicyEditor(@js((bool) $policyError))" x-ref="form">
            @csrf @method('PUT')
            <textarea name="sync_templates" x-ref="policy" hidden>{{ old('sync_templates', json_encode($templates, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) }}</textarea>
            <button type="button" class="button-secondary" x-on:click="open()" @disabled($syncActive)>Edit synchronization rules</button>
            <dialog x-ref="dialog" class="policy-dialog" aria-labelledby="policy-editor-title" x-on:keydown.escape.capture.stop.prevent="$refs.dialog.close()">
                <div class="policy-dialog-header">
                    <h3 id="policy-editor-title">Edit synchronization rules</h3>
                    <button type="button" class="policy-close" aria-label="Close editor" x-on:click="$refs.dialog.close()">&times;</button>
                </div>
                <p>Pairs use development_to_staging, staging_to_production, or another explicit pair. theme/files/plugins/uploads accept booleans or include/exclude lists; tables maps unprefixed names to booleans; options lists option names. Omitted rules select nothing.</p>
                <div class="policy-editor" wire:ignore x-ref="editor" aria-label="Pair policies JSON editor"></div>
                @if ($policyError)<p class="notice error" role="alert">{{ $policyError }}</p>@endif
                <p class="notice error" role="alert" x-cloak x-show="error" x-text="error"></p>
                <div class="policy-dialog-actions">
                    <button type="button" class="button-secondary" x-on:click="$refs.dialog.close()">Cancel</button>
                    <button type="button" x-on:click="save()" @disabled($syncActive)>Save and apply managed configuration</button>
                </div>
            </dialog>
        </form>
        <noscript><p class="notice error">JavaScript is required to edit synchronization rules.</p></noscript>
        @if ($site->environments->count() > 1)
            <h3>Run synchronization</h3>
            <p>The destination is modified according to the selected pair's policy. Back up destination data first. SSH must be enabled on both environments.</p>
            <form method="post" action="{{ route($routePrefix.'.sync.run', $routeParameters) }}">
                @csrf
                <fieldset @disabled($syncActive)>
                <label>Source<select name="source">@foreach ($site->environments as $endpoint)<option value="{{ $endpoint->name }}" @selected(old('source', 'development') === $endpoint->name)>{{ ucfirst($endpoint->name) }}</option>@endforeach</select></label>
                <label>Destination<select name="destination">@foreach ($site->environments as $endpoint)<option value="{{ $endpoint->name }}" @selected(old('destination', 'staging') === $endpoint->name)>{{ ucfirst($endpoint->name) }}</option>@endforeach</select></label>
                <label>For production writes, type production<input name="production_confirmation" autocomplete="off"></label>
                <label><input type="checkbox" name="temporary_ssh" value="1" @checked(old('temporary_ssh'))> If SSH is disabled, I permit temporarily enabling it for this sync and disabling it again afterward.</label>
                <button>Run environment sync</button>
                </fieldset>
            </form>
        @endif
    @else
        <pre>{{ json_encode($templates, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
    @endif
    @if ($syncRuns->isNotEmpty())
        <h3>Recent synchronizations</h3>
        <p>Reload this site record to refresh queued or running operations.</p>
        @foreach ($syncRuns as $run)
            <p>{{ ucfirst($run->source) }} &rarr; {{ ucfirst($run->destination) }}: <strong>{{ $run->state }}</strong>
                @if ($run->finished_at) &middot; {{ $run->finished_at->toDateTimeString() }} @endif
                @if ($run->ssh_restored) &middot; Temporary SSH restored @endif
            </p>
            @if ($run->error)<p class="notice error">{{ $run->error }}</p>@endif
            @if ($canManageSites && in_array($run->state, ['queued', 'running', 'unknown'], true))
                <form method="post" action="{{ route($routePrefix.'.sync.reconcile', $routeParameters + ['run' => $run->id]) }}">
                    @csrf
                    <button class="button button-secondary">Reconcile worker status</button>
                    @if ($run->state === 'unknown')
                        <label><input type="checkbox" name="restore_ssh" value="1"> Retry only restoring original SSH state. This can close temporary SSH sessions; it never repeats data sync.</label>
                    @endif
                </form>
            @endif
        @endforeach
    @endif
</section>
