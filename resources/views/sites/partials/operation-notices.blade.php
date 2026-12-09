@php
    $operationIssues = collect();
    $requestMessages = [];
    foreach ($errors->getMessages() as $field => $messages) {
        foreach ($messages as $index => $message) {
            $requestMessages[] = $message;
        }
    }
    foreach ($site->environments as $instance) {
        $runtimeRun = $activeRuntimeRuns->first(fn ($run) => $instance->worker_action_pending === 'runtime:'.$run->id);
        foreach (['error', 'status_check_error'] as $field) {
            if ($instance->{$field}) $operationIssues->put('environment-'.$instance->id.'-'.$field.'-'.hash('sha256', $instance->{$field}), $instance->{$field});
        }
        $creating = $siteRecoveries->contains(fn ($operation) => $instance->worker_action_pending === 'recovery:'.$operation->id);
        if (! $instance->worker_claim_confirmed && ! $creating) {
            $operationIssues->put('environment-'.$instance->id.'-reservation', \MM\Aeris\Support\Copy::text('pages.shared.notices.reservation'));
        }
        if (($instance->worker_action_pending || $instance->worker_deletion_pending) && ! $instance->error
            && (! $runtimeRun || $instance->worker_deletion_pending)
            && ! str_starts_with($instance->worker_action_pending ?? '', 'recovery:') && ! str_starts_with($instance->worker_action_pending ?? '', 'sync:')
            && $instance->worker_action_pending !== 'backup' && ! in_array($instance->status, ['provisioning', 'operating', 'purging'], true)) {
            $operationIssues->put('environment-'.$instance->id.'-pending', \MM\Aeris\Support\Copy::text('pages.shared.notices.uncertain'));
        }
        $backup = $siteBackups->firstWhere('site_environment_id', $instance->id);
        if ($backup?->error && ($backup->state !== 'ready' || $backup->worker_cleanup_pending)) $operationIssues->put('backup-'.$backup->id.'-'.hash('sha256', $backup->error), $backup->error);
    }
    foreach ($siteRecoveries as $recovery) {
        if ($recovery->error && in_array($recovery->state, ['queued', 'running', 'unknown', 'failed'], true)) $operationIssues->put('recovery-'.$recovery->id.'-'.hash('sha256', $recovery->error), $recovery->error);
    }
    foreach ($syncRuns as $run) {
        if ($run->error && (in_array($run->state, ['queued', 'running', 'unknown'], true) || $run->id === $syncRuns->first()?->id)) $operationIssues->put('sync-'.$run->id.'-'.hash('sha256', $run->error), $run->error);
    }
    foreach ($activeRuntimeRuns as $run) {
        if ($run->error || ! in_array($run->state, ['reserved', 'submitted', 'queued', 'running'], true)) {
            $message = $run->error ?: \MM\Aeris\Support\Copy::text('pages.shared.notices.uncertain');
            $operationIssues->put('runtime-'.$run->id.'-'.hash('sha256', $message), $message);
        }
    }
    foreach ($managedRoutes->flatten(1) as $route) {
        if ($route->error) $operationIssues->put('route-'.$route->id.'-'.hash('sha256', $route->error), $route->error);
    }
    if ($site->sync_error) $operationIssues->put('sync-policy-'.hash('sha256', $site->sync_error), $site->sync_error);
@endphp
@include('aeris::components.notice-source', ['modelMessages' => $operationIssues, 'noticeSource' => 'site',
    'reviewAnchor' => $site->environments->contains(fn ($environment) => $environment->worker_action_pending || $environment->worker_deletion_pending || ! $environment->worker_claim_confirmed)
        || $siteRecoveries->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->isNotEmpty()
        || $syncRuns->whereIn('state', ['queued', 'running', 'unknown'])->isNotEmpty()
        || $siteBackups->whereIn('state', ['queued', 'running', 'transferring', 'unknown'])->isNotEmpty()
        ? '#operation-review-heading' : null])
