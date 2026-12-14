<div x-data="{ search: '' }">
    <div x-cloak>
        <label for="organization-site-search">@copy('pages.organizations.sites.table.search-sites')</label>
        <input id="organization-site-search" type="search" x-model="search" placeholder="@copy('pages.organizations.sites.table.search-by-name-or-slug')">
    </div>
    <div class="card table-scroll">
        <table class="data-table organization-sites-table">
            <thead><tr><th scope="col">@copy('pages.organizations.sites.table.site')</th><th scope="col">@copy('pages.organizations.sites.table.status')</th><th scope="col">@copy('pages.organizations.sites.table.address')</th></tr></thead>
            @forelse ($sites as $site)
                @php($customerSiteTable = ($siteTableMode ?? 'management') === 'customer')
                @php($siteUrl = route($customerSiteTable ? 'customer.sites.show' : 'organizations.sites.show', [$organization->id, $site->id]))
                <tbody data-search="{{ mb_strtolower($site->title.' '.$site->slug) }}" x-show="$el.dataset.search.includes(search.trim().toLowerCase())">
                    <tr class="organization-site-heading">
                        <th scope="rowgroup" colspan="3">
                            <a class="site-name" href="{{ $siteUrl }}">{{ $site->title }}</a>
                            <span class="site-meta">{{ $site->slug }}</span>
                            @if (! $customerSiteTable && $site->environments->contains(fn ($environment) => $environment->worker_deletion_pending || $environment->worker_action_pending || ! $environment->worker_claim_confirmed))
                                <a class="organization-site-review" href="{{ $siteUrl }}#operation-review">@copy('pages.organizations.sites.table.review-operation')</a>
                            @endif
                        </th>
                    </tr>
                    @forelse ($site->environments as $environment)
                        <tr class="organization-environment-row">
                            <td><a href="{{ $siteUrl }}{{ $customerSiteTable ? '' : '#environment-'.$environment->id }}">{{ config('aeris-copy.pages.organizations.sites.table.environment-names.'.$environment->name, ucfirst($environment->name)) }}</a></td>
                            <td><span class="status status-{{ $environment->displayStatus() }}">{{ config('aeris-copy.pages.organizations.sites.table.statuses.'.$environment->statusLabel(), $environment->statusLabel()) }}</span></td>
                            <td>@if ($environment->url)<a href="{{ $environment->url }}" target="_blank" rel="noopener noreferrer">{{ $environment->url }}</a>@else <span class="muted">@copy('pages.organizations.sites.table.address-pending')</span> @endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="3">@copy('pages.organizations.sites.table.no-environments-yet')</td></tr>
                    @endforelse
                </tbody>
            @empty
                <tbody><tr><td colspan="3">@copy('pages.organizations.sites.table.no-sites-yet')</td></tr></tbody>
            @endforelse
            @if ($sites->isNotEmpty())
                <tbody x-cloak x-show="search.trim() &amp;&amp; !@js($sites->map(fn ($site) => mb_strtolower($site->title.' '.$site->slug))->values()->all()).some(name => name.includes(search.trim().toLowerCase()))"><tr><td colspan="3">@copy('pages.organizations.sites.table.no-sites-match-your-search')</td></tr></tbody>
            @endif
        </table>
    </div>
</div>
