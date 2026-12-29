@php
    $issueActions = \MM\Aeris\Sites\Services\IssueActions::forCustomer($canManageSites);
@endphp
<div id="site-issues" data-site-issues>
@if ($siteIssues->isNotEmpty())
    <section class="card site-issues" aria-labelledby="site-issues-heading">
        <h2 id="site-issues-heading">@copy('pages.shared.issues.heading')</h2>
        <div class="table-scroll">
            <table class="data-table site-issue-table">
                <thead><tr><th scope="col">@copy('pages.shared.issues.columns.environment')</th><th scope="col">@copy('pages.shared.issues.columns.problem')</th><th scope="col">@copy('pages.shared.issues.columns.since')</th><th scope="col">@copy('pages.shared.issues.columns.actions')</th></tr></thead>
                <tbody>
                @foreach ($siteIssues as $issue)
                    @php
                        $actions = $issueActions->forIssue($issue, $site);
                        $owner = $issue['owner'] === 'customer' && $actions === [] ? 'team' : $issue['owner'];
                    @endphp
                    <tr class="site-issue" data-issue="{{ $issue['key'] }}" data-issue-owner="{{ $owner }}">
                        <td><span class="status status-failed site-issue-scope">{{ $issue['scope'] }}</span></td>
                        <td class="site-issue-body"><strong class="site-issue-title">{{ $issue['title'] }}</strong><p class="site-issue-reason">{{ $issue['reason'] }}</p><p class="site-issue-owner site-issue-owner-{{ $owner }}">@copy('pages.shared.issues.owners.'.$owner)</p></td>
                        <td class="site-issue-since">@if ($issue['at'])<time datetime="{{ $issue['at']->toIso8601String() }}">{{ $issue['at']->timezone(config('app.timezone'))->format('M j, g:i A T') }}</time>@else — @endif</td>
                        <td>
                            <div class="action-bar">
                                @foreach ($actions as $action)
                                    @include('aeris::sites.partials.issue-action', ['action' => $action, 'issueKey' => $issue['key']])
                                @endforeach
                            </div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
</div>
