<h1>@copy('pages.infrastructure.title')</h1>
<nav class="section-nav" aria-label="@copy('pages.infrastructure.title')">
    <a href="{{ route('workers.index') }}" @if ($activeTab === 'workers') aria-current="page" @endif>@copy('pages.infrastructure.workers')</a>
    <a href="{{ route('infrastructure.sizes') }}" @if ($activeTab === 'sizes') aria-current="page" @endif>@copy('pages.infrastructure.sizes')</a>
    <a href="{{ route('backups.index') }}" @if ($activeTab === 'backups') aria-current="page" @endif>@copy('pages.infrastructure.backups')</a>
    @if (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin && app(\MM\Aeris\Features\Features::class)->enabled('aeris.wordpress-hosting'))
        <a href="{{ route('infrastructure.provider-sizes') }}" @if ($activeTab === 'provider-sizes') aria-current="page" @endif>@copy('pages.provider-sizes.title')</a>
        @if (app(\MM\Aeris\Workers\Services\WorkerPools::class)->enabled())
            <a href="{{ route('infrastructure.pools.index') }}" @if ($activeTab === 'pools') aria-current="page" @endif>@copy('pages.worker-pools.title')</a>
            <a href="{{ route('infrastructure.profiles') }}" @if ($activeTab === 'profiles') aria-current="page" @endif>@copy('pages.provisioning-profiles.title')</a>
        @endif
        <a href="{{ route('infrastructure.settings') }}" @if ($activeTab === 'settings') aria-current="page" @endif>@copy('pages.settings.navigation.general')</a>
    @endif
</nav>
