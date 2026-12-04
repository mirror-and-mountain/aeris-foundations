@php
    $userIssueMessage = \MM\Aeris\Support\Copy::text('sites.operation-notices.we-couldn-t-confirm-this-operation-completed-please-get-help-before-tryi');
    $operationIssues = collect();
    $requestMessages = [];
    foreach ($errors->getMessages() as $field => $messages) {
        foreach ($messages as $index => $message) {
            $requestMessages[] = $userRecord && in_array($field, ['worker', 'recovery', 'backup', 'routing', 'ssh', 'address'], true) ? $userIssueMessage : $message;
        }
    }
    foreach ($site->environments as $instance) {
        foreach (['error', 'status_check_error'] as $field) {
            if ($instance->{$field}) $operationIssues->put('environment-'.$instance->id.'-'.$field.'-'.hash('sha256', $instance->{$field}), $userRecord ? $userIssueMessage : $instance->{$field});
        }
        $creating = $siteRecoveries->contains(fn ($operation) => $instance->worker_action_pending === 'recovery:'.$operation->id);
        if (! $instance->worker_claim_confirmed && ! $creating) {
            $operationIssues->put('environment-'.$instance->id.'-reservation', \MM\Aeris\Support\Copy::text('common.notices.reservation'));
        }
        if (($instance->worker_action_pending || $instance->worker_deletion_pending) && ! $instance->error
            && ! str_starts_with($instance->worker_action_pending ?? '', 'recovery:') && ! str_starts_with($instance->worker_action_pending ?? '', 'sync:')
            && $instance->worker_action_pending !== 'backup' && ! in_array($instance->status, ['provisioning', 'operating', 'purging'], true)) {
            $operationIssues->put('environment-'.$instance->id.'-pending', \MM\Aeris\Support\Copy::text('common.notices.uncertain'));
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
@endphp
@include('aeris::components.notice-source', ['modelMessages' => $operationIssues, 'noticeSource' => 'site'])
