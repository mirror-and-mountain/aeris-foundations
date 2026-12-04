@php($userTable = $siteTableMode === 'user')
<div x-data="{ search: '' }">
    <div x-cloak>
        <label for="organization-site-search">@copy('sites.organization-table.search-sites')</label>
        <input id="organization-site-search" type="search" x-model="search" placeholder="@copy('sites.organization-table.search-by-name-or-slug')">
    </div>
    <div class="card table-scroll">
        <table class="site-table">
            <thead><tr><th scope="col">@copy('sites.organization-table.site')</th><th scope="col">@copy('sites.organization-table.environments')</th><th scope="col">@copy('sites.organization-table.status')</th></tr></thead>
            <tbody>
            @forelse ($sites as $site)
                <tr data-search="{{ mb_strtolower($site->title.' '.$site->slug) }}" x-show="$el.dataset.search.includes(search.trim().toLowerCase())">
                    <td><a class="site-name" href="{{ $userTable ? route('user.organizations.sites.show', [$organization->id, $site->id]) : route('organizations.sites.show', [$organization->id, $site->id]) }}">{{ $site->title }}</a><span class="site-meta">{{ $site->slug }}</span></td>
                    <td>@forelse ($site->environments as $environment)<p><a href="{{ route($userTable ? 'user.organizations.sites.show' : 'organizations.sites.show', [$organization->id, $site->id]) }}#environment-{{ $environment->id }}">{{ config('aeris-copy.sites.organization-table.environment-names.'.$environment->name, ucfirst($environment->name)) }}</a></p>@empty @copy('sites.organization-table.no-environments-yet') @endforelse</td>
                    <td>
                        @foreach ($site->environments as $environment)
                            <p><span class="site-meta">{{ config('aeris-copy.sites.organization-table.environment-names.'.$environment->name, ucfirst($environment->name)) }}</span><span class="status status-{{ $environment->displayStatus() }}">{{ config('aeris-copy.sites.organization-table.statuses.'.$environment->statusLabel(), $environment->statusLabel()) }}</span></p>
                            @if ($environment->worker_deletion_pending || $environment->worker_action_pending || ! $environment->worker_claim_confirmed)
                                <span class="site-meta">@copy('sites.organization-table.an-operation-or-reservation-needs-review-open-the-site-record-for-detail')</span>
                            @endif
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="3">@copy('sites.organization-table.no-sites-yet')</td></tr>
            @endforelse
            @if ($sites->isNotEmpty())
                <tr x-cloak x-show="search.trim() &amp;&amp; !@js($sites->map(fn ($site) => mb_strtolower($site->title.' '.$site->slug))->values()->all()).some(name => name.includes(search.trim().toLowerCase()))"><td colspan="3">@copy('sites.organization-table.no-sites-match-your-search')</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</div>
