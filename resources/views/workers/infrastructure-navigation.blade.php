<h1>@copy('pages.infrastructure.title')</h1>
<nav class="section-nav" aria-label="@copy('pages.infrastructure.title')">
    <a href="{{ route('workers.index') }}" @if ($activeTab === 'workers') aria-current="page" @endif>@copy('pages.infrastructure.workers')</a>
    <a href="{{ route('infrastructure.sizes') }}" @if ($activeTab === 'sizes') aria-current="page" @endif>@copy('pages.infrastructure.sizes')</a>
    <a href="{{ route('backups.index') }}" @if ($activeTab === 'backups') aria-current="page" @endif>@copy('pages.infrastructure.backups')</a>
</nav>
