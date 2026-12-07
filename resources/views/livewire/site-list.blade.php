<div @if ($sites->contains(fn ($site) => $site->rootEnvironment?->worker_claim_confirmed && $site->rootEnvironment?->status === 'provisioning')) wire:poll.5s.visible @endif x-data="{ search: '' }">
    <h1>@copy('pages.sites.list.development-sites') @include('aeris::guides.trigger', ['guide' => 'livewire.site-list.sites', 'title' => \MM\Aeris\Support\Copy::text('guides.portal.site-list.sites.heading')])</h1>

    @if (\MM\Aeris\Portal\Models\PortalSetting::current()->localSiteCreationEnabled())
        @if ($hasWorkers)
            <a class="button" href="{{ route('sites.create') }}" wire:navigate>@copy('pages.sites.list.create-a-site')</a>
        @else
            <p class="notice">@copy('pages.sites.list.register-a') <a href="{{ route('workers.index') }}">@copy('pages.sites.list.worker')</a> @copy('pages.sites.list.before-creating-a-site')</p>
        @endif
    @else
        <p class="muted">@copy('pages.sites.list.local-site-creation-is-disabled-in-portal-settings-existing-sites-remain')</p>
    @endif

    @php
        $listMessages = collect($remoteWorkerErrors)->map(fn ($message) => \MM\Aeris\Support\Copy::text('pages.sites.list.worker-unavailable-value', ['value' => $message]))->merge($errors->all());
        foreach ($sites as $record) {
            $instance = $record->rootEnvironment;
            if ($instance && ! $instance->worker_claim_confirmed) $listMessages->push(\MM\Aeris\Support\Copy::text('pages.shared.notices.reservation'));
            elseif ($instance?->error && in_array($instance->status, ['failed', 'purge_failed', 'missing'], true)) $listMessages->push($instance->error);
        }
    @endphp
    @include('aeris::components.notice-source', ['modelMessages' => $listMessages, 'noticeSource' => 'site-list'])

    <div x-cloak>
        <label for="local-site-search">@copy('pages.sites.list.search-sites')</label>
        <input id="local-site-search" type="search" x-model="search" placeholder="@copy('pages.sites.list.search-by-name-or-slug')">
    </div>
    <div class="card table-scroll">
        <table class="data-table">
            <thead><tr><th scope="col">@copy('pages.sites.list.site')</th><th scope="col">@copy('pages.sites.list.environments')</th><th scope="col">@copy('pages.sites.list.status')</th><th scope="col">@copy('pages.sites.list.worker-2')</th></tr></thead>
            <tbody>
            @forelse ($sites as $site)
                @php($environment = $site->rootEnvironment)
                <tr wire:key="site-{{ $site->id }}" data-search="{{ mb_strtolower($site->title.' '.$site->slug) }}" x-show="$el.dataset.search.includes(search.trim().toLowerCase())">
                    <td><a class="site-name" href="{{ route('sites.show', $site) }}" wire:navigate>{{ $site->title }}</a><span class="site-meta">{{ $site->slug }}</span></td>
                    <td>@forelse ($site->environments as $instance)<p><a href="{{ route('sites.show', $site) }}#environment-{{ $instance->id }}" wire:navigate>{{ config('aeris-copy.pages.sites.list.environment-names.'.$instance->name, ucfirst($instance->name)) }}</a></p>@empty @copy('pages.sites.list.no-environments-yet') @endforelse</td>
                    <td>
                        @foreach ($site->environments as $instance)<p><span class="site-meta">{{ config('aeris-copy.pages.sites.list.environment-names.'.$instance->name, ucfirst($instance->name)) }}</span><span class="status status-{{ $instance->displayStatus() }}">{{ config('aeris-copy.pages.sites.list.statuses.'.$instance->statusLabel(), $instance->statusLabel()) }}</span></p>@endforeach
                    </td>
                    <td>@if ($environment?->workerConnection)<a href="{{ route('workers.show', $environment->workerConnection) }}" wire:navigate>{{ $environment->workerConnection->name }}</a>@else{{ $environment?->worker_connection_id ? \MM\Aeris\Support\Copy::text('pages.sites.list.missing-connection') : \MM\Aeris\Support\Copy::text('pages.sites.list.no-worker-assigned') }}@endif</td>
                </tr>
            @empty
                <tr><td colspan="4">@copy('pages.sites.list.no-local-sites-yet')</td></tr>
            @endforelse
            @if ($sites->isNotEmpty())
                <tr x-cloak x-show="search.trim() &amp;&amp; !@js($sites->map(fn ($site) => mb_strtolower($site->title.' '.$site->slug))->values()->all()).some(name => name.includes(search.trim().toLowerCase()))"><td colspan="4">@copy('pages.sites.list.no-sites-match-your-search')</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</div>
