@php($manageHosting = auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin && app(\MM\Aeris\Features\Features::class)->enabled('aeris.web-hosting'))
@php($poolsEnabled = $manageHosting && app(\MM\Aeris\Workers\Services\WorkerPools::class)->enabled())
<h1>@copy('pages.infrastructure.title')</h1>
<nav class="section-nav" aria-label="@copy('pages.infrastructure.title')">
    <a href="{{ route('workers.index') }}" @if ($activeTab === 'workers') aria-current="page" @endif>@copy('pages.infrastructure.tabs.workers')</a>
    <a href="{{ route('backups.index') }}" @if ($activeTab === 'backups') aria-current="page" @endif>@copy('pages.infrastructure.tabs.backups')</a>
    <a href="{{ route('infrastructure.sizes') }}" @if ($activeTab === 'sizes') aria-current="page" @endif>@copy('pages.infrastructure.tabs.sizes')</a>
    <a href="{{ route('infrastructure.calculator') }}" @if ($activeTab === 'calculator') aria-current="page" @endif>@copy('pages.infrastructure.tabs.calculator')</a>
    @if ($poolsEnabled)
        <a href="{{ route('infrastructure.locations.index') }}" @if ($activeTab === 'locations') aria-current="page" @endif>@copy('pages.infrastructure.tabs.locations')</a>
    @endif
    @if ($manageHosting)
        <a href="{{ route('infrastructure.provider-sizes') }}" @if ($activeTab === 'provider-sizes') aria-current="page" @endif>@copy('pages.infrastructure.tabs.provider-sizes')</a>
    @endif
    @if ($poolsEnabled)
        <a href="{{ route('infrastructure.profiles') }}" @if ($activeTab === 'profiles') aria-current="page" @endif>@copy('pages.infrastructure.tabs.profiles')</a>
        <a href="{{ route('infrastructure.pools.index') }}" @if ($activeTab === 'pools') aria-current="page" @endif>@copy('pages.infrastructure.tabs.pools')</a>
    @endif
</nav>
<p class="section-intro">@copy('pages.infrastructure.definitions.'.$activeTab)@if ($manageHosting) @include('aeris::guides.trigger', ['guide' => 'workers.infrastructure.setup', 'title' => \MM\Aeris\Support\Copy::text('pages.infrastructure.guide')])@endif</p>
