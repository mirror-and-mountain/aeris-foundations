@php($userTable = $siteTableMode === 'user')
<div x-data="{ search: '' }">
    <div x-cloak>
        <label for="organization-site-search">Search sites</label>
        <input id="organization-site-search" type="search" x-model="search" placeholder="Search by name or slug">
    </div>
    <div class="card table-scroll">
        <table class="site-table">
            <thead><tr><th scope="col">Site</th><th scope="col">Environments</th><th scope="col">Status</th></tr></thead>
            <tbody>
            @forelse ($sites as $site)
                <tr data-search="{{ mb_strtolower($site->title.' '.$site->slug) }}" x-show="$el.dataset.search.includes(search.trim().toLowerCase())">
                    <td><a class="site-name" href="{{ $userTable ? route('user.organizations.sites.show', [$organization->id, $site->id]) : route('organizations.sites.show', [$organization->id, $site->id]) }}">{{ $site->title }}</a><span class="site-meta">{{ $site->slug }}</span></td>
                    <td>@forelse ($site->environments as $environment)<p><a href="{{ route($userTable ? 'user.organizations.sites.show' : 'organizations.sites.show', [$organization->id, $site->id]) }}#environment-{{ $environment->id }}">{{ ucfirst($environment->name) }}</a></p>@empty No environments yet. @endforelse</td>
                    <td>
                        @foreach ($site->environments as $environment)
                            <p><span class="site-meta">{{ ucfirst($environment->name) }}</span><span class="status status-{{ $environment->status }}">{{ $environment->statusLabel() }}</span></p>
                            @if ($environment->worker_deletion_pending || $environment->worker_action_pending || ! $environment->worker_claim_confirmed)
                                <span class="site-meta">An operation or reservation needs review. Open the site record for details.</span>
                            @endif
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="3">No sites yet.</td></tr>
            @endforelse
            @if ($sites->isNotEmpty())
                <tr x-cloak x-show="search.trim() &amp;&amp; !@js($sites->map(fn ($site) => mb_strtolower($site->title.' '.$site->slug))->values()->all()).some(name => name.includes(search.trim().toLowerCase()))"><td colspan="3">No sites match your search.</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</div>
