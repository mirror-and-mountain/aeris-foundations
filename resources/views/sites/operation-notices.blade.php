@php
    $userIssueMessage = "We couldn't confirm this operation completed. Please get help before trying again.";
    $operationIssues = collect();
    foreach ($errors->getMessages() as $field => $messages) {
        foreach ($messages as $index => $message) {
            $operationIssues->put('request-'.$field.'-'.$index.'-'.hash('sha256', $message), $userRecord && in_array($field, ['worker', 'recovery', 'backup', 'routing', 'ssh', 'address'], true) ? $userIssueMessage : $message);
        }
    }
    foreach ($site->environments as $instance) {
        foreach (['error', 'status_check_error'] as $field) {
            if ($instance->{$field}) $operationIssues->put('environment-'.$instance->id.'-'.$field.'-'.hash('sha256', $instance->{$field}), $userRecord ? $userIssueMessage : $instance->{$field});
        }
        $creating = $siteRecoveries->contains(fn ($operation) => $instance->worker_action_pending === 'recovery:'.$operation->id && in_array($operation->state, ['queued', 'running'], true) && ! $operation->error);
        if (! $instance->worker_claim_confirmed && ! $creating) {
            $operationIssues->put('environment-'.$instance->id.'-reservation', $userRecord
                ? "We couldn't confirm this environment is ready. Please get help before trying again."
                : 'The creation outcome is unconfirmed. Inspect the worker and site data before releasing this reservation.');
        }
        $backup = $siteBackups->firstWhere('site_environment_id', $instance->id);
        if ($backup?->error && ($backup->state !== 'ready' || $backup->worker_cleanup_pending)) $operationIssues->put('backup-'.$backup->id.'-'.hash('sha256', $backup->error), $userRecord ? $userIssueMessage : $backup->error);
    }
    foreach ($siteRecoveries as $recovery) {
        if ($recovery->error && in_array($recovery->state, ['queued', 'running', 'unknown', 'failed'], true)) $operationIssues->put('recovery-'.$recovery->id.'-'.hash('sha256', $recovery->error), $userRecord ? $userIssueMessage : $recovery->error);
    }
    foreach ($syncRuns as $run) {
        if ($run->error && (in_array($run->state, ['queued', 'running', 'unknown'], true) || $run->id === $syncRuns->first()?->id)) $operationIssues->put('sync-'.$run->id.'-'.hash('sha256', $run->error), $userRecord ? $userIssueMessage : $run->error);
    }
    foreach ($managedRoutes->flatten(1) as $route) {
        if ($route->error) $operationIssues->put('route-'.$route->id.'-'.hash('sha256', $route->error), $userRecord ? $userIssueMessage : $route->error);
    }
    if ($site->sync_error) $operationIssues->put('sync-policy-'.hash('sha256', $site->sync_error), $userRecord ? $userIssueMessage : $site->sync_error);
    $issueKey = hash('sha256', $operationIssues->toJson());
@endphp
<div data-operation-notices>
    @if ($operationIssues->isNotEmpty())
        <div class="notice error" role="alert" x-show="!dismissedIssues.includes(@js($issueKey))">
            <div class="policy-dialog-header">
                <strong>Something needs attention</strong>
                <button type="button" class="policy-close" aria-label="Dismiss error" x-on:click="dismissedIssues.push(@js($issueKey))">×</button>
            </div>
            <ul>@foreach ($operationIssues->unique() as $message)<li>{{ $message }}</li>@endforeach</ul>
            @if ($userRecord) @include('aeris::components.support-contact') @endif
        </div>
    @endif
</div>
