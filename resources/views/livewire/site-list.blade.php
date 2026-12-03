<div @if ($sites->contains(fn ($site) => $site->developmentEnvironment?->worker_claim_confirmed && $site->developmentEnvironment?->status === 'provisioning')) wire:poll.5s.visible @endif x-data="{ search: '' }">
    <h1>Development sites</h1>
    <p class="muted">Sites use a registered worker. @if (config('aeris.access_mode') === 'local')Local access mode must remain on localhost.@else Public site routing must be configured separately.@endif</p>
    @if (\MM\Aeris\Models\PortalSetting::current()->localSiteCreationEnabled())
        @if ($hasWorkers)
            <a class="button" href="{{ route('sites.create') }}" wire:navigate>Create a site</a>
        @else
            <p class="notice">Register a <a href="{{ route('workers.index') }}">worker</a> before creating a site.</p>
        @endif
    @else
        <p class="muted">Local site creation is disabled in portal settings. Existing sites remain manageable.</p>
    @endif

    @if ($notice)
        <p class="notice" role="status">{{ $notice }}</p>
    @endif
    @foreach ($remoteWorkerErrors as $remoteWorkerError)
        <p class="notice error">Worker unavailable: {{ $remoteWorkerError }}</p>
    @endforeach
    @if ($errors->has('worker'))
        <p class="notice error" role="alert">{{ $errors->first('worker') }}</p>
    @endif

    <div x-cloak>
        <label for="local-site-search">Search sites</label>
        <input id="local-site-search" type="search" x-model="search" placeholder="Search by name or slug">
    </div>
    <div class="card table-scroll">
        <table class="site-table">
            <thead><tr><th scope="col">Site</th><th scope="col">Environments</th><th scope="col">Status</th><th scope="col">Worker</th></tr></thead>
            <tbody>
            @forelse ($sites as $site)
                @php($environment = $site->developmentEnvironment)
                <tr wire:key="site-{{ $site->id }}" data-search="{{ mb_strtolower($site->title.' '.$site->slug) }}" x-show="$el.dataset.search.includes(search.trim().toLowerCase())">
                    <td><a class="site-name" href="{{ route('sites.show', $site) }}" wire:navigate>{{ $site->title }}</a><span class="site-meta">{{ $site->slug }}</span></td>
                    <td>@forelse ($site->environments as $instance)<p><a href="{{ route('sites.show', $site) }}#environment-{{ $instance->id }}" wire:navigate>{{ ucfirst($instance->name) }}</a></p>@empty No environments yet. @endforelse</td>
                    <td>
                        @foreach ($site->environments as $instance)<p><span class="site-meta">{{ ucfirst($instance->name) }}</span><span class="status status-{{ $instance->status }}">{{ $instance->statusLabel() }}</span></p>@endforeach
                        @if ($environment && ! $environment->worker_claim_confirmed)
                            <p class="notice error">The worker's creation outcome is unconfirmed. This portal cannot safely manage a matching worker site. Inspect the worker and any site data before releasing this reservation; releasing it does not delete worker data. Do not release it while the request may still be running.</p>
                        @elseif ($environment?->status === 'provisioning')
                            <p class="spinner" role="status">Provisioning is running. This list refreshes automatically.</p>
                        @elseif (in_array($environment?->status, ['failed', 'purge_failed', 'missing'], true))
                            <p class="notice error">{{ $environment?->error ?: 'Environment unavailable. Inspect the worker log.' }}</p>
                        @endif
                    </td>
                    <td>@if ($environment?->workerConnection)<a href="{{ route('workers.show', $environment->workerConnection) }}" wire:navigate>{{ $environment->workerConnection->name }}</a>@else{{ $environment?->worker_connection_id ? 'Missing connection' : 'No worker assigned' }}@endif</td>
                </tr>
            @empty
                <tr><td colspan="4">No local sites yet.</td></tr>
            @endforelse
            @if ($sites->isNotEmpty())
                <tr x-cloak x-show="search.trim() &amp;&amp; !@js($sites->map(fn ($site) => mb_strtolower($site->title.' '.$site->slug))->values()->all()).some(name => name.includes(search.trim().toLowerCase()))"><td colspan="4">No sites match your search.</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</div>
