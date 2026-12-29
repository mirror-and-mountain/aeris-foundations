@php
    $issueActions = \MM\Aeris\Sites\Services\IssueActions::forOperator(auth('web')->user());
    $siteIssues ??= app(\MM\Aeris\Sites\Services\EnvironmentIssues::class)->forSite($site, [
        'recoveries' => $siteRecoveries, 'syncRuns' => $syncRuns, 'backups' => $siteBackups,
        'runtimeRuns' => $activeRuntimeRuns, 'routes' => $managedRoutes->flatten(1),
    ]);
    $forceEnvironment = session('issue_force') !== null ? (int) session('issue_force') : null;
    $siteBusy = $site->environments->contains(fn ($environment) => $environment->worker_action_pending || $environment->worker_deletion_pending)
        || $siteRecoveries->whereIn('state', ['queued', 'running', 'unknown'])->isNotEmpty()
        || $syncRuns->whereIn('state', ['queued', 'running', 'unknown'])->isNotEmpty();
    $showStopAll = $siteBusy && $issueActions->allows('site.stop', $site);
    $hasIssues = $siteIssues->isNotEmpty();
@endphp
<div id="site-issues" data-site-issues>
@if ($hasIssues || $showStopAll)
    <div @if ($hasIssues) class="card site-issues" role="region" aria-labelledby="site-issues-heading" @else class="site-record-actions" @endif>
        <div class="{{ $hasIssues ? 'card-header' : 'action-bar' }}">
            @if ($hasIssues)
                <h2 id="site-issues-heading">@copy('pages.shared.issues.heading')</h2>
            @endif
            @if ($showStopAll)
                <div x-data="{ busy: false }">
                    <button type="button" class="button-secondary button-danger" x-on:click="$refs.hardStop.showModal()">@copy('pages.shared.issues.actions.stop-all')</button>
                    <x-aeris::modal class="dialog-sm" x-ref="hardStop" aria-labelledby="hard-stop-heading" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.hardStop.close()">
                        <div class="dialog-header"><h3 id="hard-stop-heading">@copy('pages.shared.issues.actions.stop-all')</h3></div>
                        <p>@copy('pages.shared.issues.stop-all.body')</p>
                        <form method="post" action="{{ route($siteRoutePrefix.'.emergency-stop', $routeParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                            @csrf
                            <label>@copy('pages.shared.issues.force.confirm', ['slug' => $site->slug])<input name="confirmation" required autocomplete="off"></label>
                            <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.hardStop.close()" :disabled="busy">@copy('pages.shared.issues.force.cancel')</button><button type="submit" class="button-danger" :disabled="busy">@copy('pages.shared.issues.actions.stop-all')</button></div>
                        </form>
                    </x-aeris::modal>
                </div>
            @endif
        </div>
        @if ($hasIssues)
            <div class="table-scroll">
                <table class="data-table site-issue-table">
                    <thead><tr><th scope="col">@copy('pages.shared.issues.columns.environment')</th><th scope="col">@copy('pages.shared.issues.columns.problem')</th><th scope="col">@copy('pages.shared.issues.columns.since')</th><th scope="col">@copy('pages.shared.issues.columns.actions')</th></tr></thead>
                    <tbody>
                    @foreach ($siteIssues as $issue)
                        <tr class="site-issue" data-issue="{{ $issue['key'] }}">
                            <td><span class="status status-failed site-issue-scope">{{ $issue['scope'] }}</span></td>
                            <td class="site-issue-body">
                                <strong class="site-issue-title">{{ $issue['title'] }}</strong>
                                <p class="site-issue-reason">{{ $issue['reason'] }}</p>
                                @if ($issue['detail'])
                                    <details class="site-issue-detail"><summary>@copy('pages.shared.issues.technical')</summary><p>{!! nl2br(e($issue['detail'])) !!}</p></details>
                                @endif
                            </td>
                            <td class="site-issue-since">@if ($issue['at'])<time datetime="{{ $issue['at']->toIso8601String() }}">{{ $issue['at']->timezone(config('app.timezone'))->format('M j, g:i A T') }}</time>@else — @endif</td>
                            <td>
                                <div class="action-bar">
                                    @foreach ($issueActions->forIssue($issue, $site, $forceEnvironment, (int) session('emergency_unproven')) as $action)
                                        @include('aeris::sites.partials.issue-action', ['action' => $action, 'issueKey' => $issue['key']])
                                    @endforeach
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endif
</div>
