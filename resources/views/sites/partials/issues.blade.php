@php
    $issueUser = auth('web')->user();
    $issueSuperAdmin = $issueUser?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin;
    $siteIssues ??= app(\MM\Aeris\Sites\Services\EnvironmentIssues::class)->forSite($site, [
        'recoveries' => $siteRecoveries, 'syncRuns' => $syncRuns, 'backups' => $siteBackups,
        'runtimeRuns' => $activeRuntimeRuns, 'routes' => $managedRoutes->flatten(1),
    ]);
    $forceEnvironment = session('issue_force');
    $hardStopAvailable = \MM\Aeris\Sites\Services\EnvironmentIssues::hardStopAvailable();
    $siteBusy = $site->environments->contains(fn ($environment) => $environment->worker_action_pending || $environment->worker_deletion_pending)
        || $siteRecoveries->whereIn('state', ['queued', 'running', 'unknown'])->isNotEmpty()
        || $syncRuns->whereIn('state', ['queued', 'running', 'unknown'])->isNotEmpty();
    $showStopAll = $issueSuperAdmin && $hardStopAvailable && ! $site->emergency_stop_requested_at && $siteBusy;
@endphp
<div id="site-issues" data-site-issues>
@if ($siteIssues->isNotEmpty() || $showStopAll)
    <section class="card site-issues" aria-labelledby="site-issues-heading">
        <div class="card-header">
            <h2 id="site-issues-heading">@copy('pages.shared.issues.heading')</h2>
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
        @if ($siteIssues->isNotEmpty())
            <div class="table-scroll">
                <table class="data-table site-issue-table">
                    <thead><tr><th scope="col">@copy('pages.shared.issues.columns.environment')</th><th scope="col">@copy('pages.shared.issues.columns.problem')</th><th scope="col">@copy('pages.shared.issues.columns.since')</th><th scope="col">@copy('pages.shared.issues.columns.actions')</th></tr></thead>
                    <tbody>
                    @foreach ($siteIssues as $issue)
                        @php
                            $environmentParameters = $issue['environment'] ? $routeParameters + ['environment' => $issue['environment']->id] : null;
                        @endphp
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
                                <div class="action-bar" x-data="{ busy: false }">
                                    @if ($issue['retry'] === 'start' && $canManageSites && $environmentParameters)
                                        <form method="post" action="{{ route($routePrefix.'.lifecycle', $environmentParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                            @csrf<input type="hidden" name="action" value="start"><button type="submit" class="icon-action" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.retry') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.retry') }}" :disabled="busy"><svg class="action-icon" aria-hidden="true"><use href="#icon-restore"></use></svg></button>
                                        </form>
                                    @endif
                                    @if ($issue['action'] === 'check' && $canManageSites && $environmentParameters)
                                        <form method="post" action="{{ route($routePrefix.'.recover', $environmentParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                            @csrf<button type="submit" class="icon-action" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.check') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.check') }}" :disabled="busy"><svg class="action-icon" aria-hidden="true"><use href="#icon-refresh"></use></svg></button>
                                        </form>
                                        @if ((int) $forceEnvironment === $issue['environment']->id)
                                            <button type="button" class="icon-action danger" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.force') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.force') }}" x-on:click="$refs.force.showModal()"><svg class="action-icon" aria-hidden="true"><use href="#icon-start"></use></svg></button>
                                            <x-aeris::modal class="dialog-sm" x-ref="force" aria-labelledby="force-{{ $issue['key'] }}" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.force.close()">
                                                <div class="dialog-header"><h3 id="force-{{ $issue['key'] }}">@copy('pages.shared.issues.force.title')</h3></div>
                                                <p>@copy('pages.shared.issues.force.body')</p>
                                                <form method="post" action="{{ route($routePrefix.'.recover', $environmentParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                                    @csrf<input type="hidden" name="force" value="1">
                                                    <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> @copy('pages.shared.issues.force.inspected')</label>
                                                    <label>@copy('pages.shared.issues.force.confirm', ['slug' => $issue['environment']->worker_site_slug])<input name="confirmation" required autocomplete="off"></label>
                                                    <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.force.close()" :disabled="busy">@copy('pages.shared.issues.force.cancel')</button><button type="submit" class="button-danger" :disabled="busy">@copy('pages.shared.issues.force.submit')</button></div>
                                                </form>
                                            </x-aeris::modal>
                                        @endif
                                    @elseif ($issue['action'] === 'release' && $issueSuperAdmin)
                                        <form method="post" action="{{ route($siteRoutePrefix.'.emergency-stop.release', $routeParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                            @csrf<button type="submit" class="icon-action" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.release') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.release') }}" :disabled="busy"><svg class="action-icon" aria-hidden="true"><use href="#icon-start"></use></svg></button>
                                        </form>
                                    @elseif ($issue['action'] === 'reservation' && $canManageSites)
                                        <button type="button" class="icon-action danger" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.reservation') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.reservation') }}" x-on:click="$refs.reservation.showModal()"><svg class="action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></button>
                                        <x-aeris::modal class="dialog-sm" x-ref="reservation" aria-labelledby="reservation-{{ $issue['key'] }}" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.reservation.close()">
                                            <div class="dialog-header"><h3 id="reservation-{{ $issue['key'] }}">@copy('pages.shared.issues.actions.reservation')</h3></div>
                                            <form method="post" action="{{ route($localSite ? 'sites.release-reservation' : 'organizations.sites.release-reservation', $routeParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                                @csrf
                                                <p>@copy('pages.sites.show.environment-card.inspect-the-worker-site-data-and-dns-first-stop-the-original-request-and')</p>
                                                <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> @copy('pages.sites.show.environment-card.i-inspected-the-worker-and-dns-and-confirmed-all-related-work-has-stoppe')</label>
                                                <label>@copy('pages.sites.show.environment-card.type-value-to-release-this-reservation', ['value' => $site->slug])<input name="confirmation" required autocomplete="off"></label>
                                                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.reservation.close()" :disabled="busy">@copy('pages.shared.issues.force.cancel')</button><button type="submit" class="button-danger" :disabled="busy">@copy('pages.sites.show.environment-card.release-reservation-only')</button></div>
                                            </form>
                                        </x-aeris::modal>
                                    @elseif ($issue['action'] === 'address' && $canManageSites && $environmentParameters)
                                        <form method="post" action="{{ route($routePrefix.'.address.reconcile', $environmentParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                            @csrf<button type="submit" class="icon-action" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.address') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.address') }}" :disabled="busy"><svg class="action-icon" aria-hidden="true"><use href="#icon-refresh"></use></svg></button>
                                        </form>
                                    @elseif ($issue['action'] === 'cancel-transfer' && $issueSuperAdmin && \MM\Aeris\Sites\Services\EnvironmentIssues::transferCancellationAvailable())
                                        @include('aeris::backups.cancel-transfer', ['cancelTransferRoute' => $siteRoutePrefix.'.backups.cancel-transfer',
                                            'cancelTransferParameters' => $routeParameters, 'cancelBackupId' => $issue['target'], 'cancelSiteSlug' => $site->slug])
                                    @endif
                                    @if (in_array($issue['action'], ['link', 'cancel-transfer'], true) && $issue['target'])
                                        <a class="icon-action" href="{{ str_starts_with($issue['target'], '#') ? $issue['target'] : '#backups' }}" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.link') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.link') }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-information"></use></svg></a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endif
</div>
