<div id="site-issues" data-site-issues>
@if ($siteIssues->isNotEmpty())
    <section class="card site-issues" aria-labelledby="site-issues-heading">
        <h2 id="site-issues-heading">@copy('pages.shared.issues.heading')</h2>
        <div class="table-scroll">
            <table class="data-table site-issue-table">
                <thead><tr><th scope="col">@copy('pages.shared.issues.columns.environment')</th><th scope="col">@copy('pages.shared.issues.columns.problem')</th><th scope="col">@copy('pages.shared.issues.columns.actions')</th></tr></thead>
                <tbody>
                @foreach ($siteIssues as $issue)
                    <tr class="site-issue" data-issue="{{ $issue['key'] }}">
                        <td><span class="status status-failed site-issue-scope">{{ $issue['scope'] }}</span></td>
                        <td class="site-issue-body"><strong class="site-issue-title">{{ $issue['title'] }}</strong><p class="site-issue-reason">{{ $issue['reason'] }}</p></td>
                        <td>
                            @if ($issue['environment'] && $canManageSites)
                                <div class="action-bar" x-data="{ busy: false }">
                                    @if ($issue['retry'])
                                        <form method="post" action="{{ route('customer.sites.environments.retry', [$organization->id, $site->id, $issue['environment']->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                            @csrf<button type="submit" class="icon-action" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.retry') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.retry') }}" :disabled="busy"><svg class="action-icon" aria-hidden="true"><use href="#icon-restore"></use></svg></button>
                                        </form>
                                    @endif
                                    @if ($issue['action'] === 'check')
                                        <form method="post" action="{{ route('customer.sites.environments.check', [$organization->id, $site->id, $issue['environment']->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                            @csrf<button type="submit" class="icon-action" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.check-customer') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.check-customer') }}" :disabled="busy"><svg class="action-icon" aria-hidden="true"><use href="#icon-refresh"></use></svg></button>
                                        </form>
                                    @endif
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
</div>
