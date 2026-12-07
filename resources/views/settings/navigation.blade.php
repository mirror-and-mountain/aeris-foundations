<h1>@copy('pages.settings.navigation.title')</h1>
<nav class="section-nav" aria-label="@copy('pages.settings.navigation.sections')">
    <a href="{{ route('settings.edit') }}" @if ($activeTab === 'general') aria-current="page" @endif>@copy('pages.settings.navigation.general')</a>
    <a href="{{ route('settings.backups') }}" @if ($activeTab === 'backups') aria-current="page" @endif>@copy('pages.settings.navigation.backups')</a>
    <a href="{{ route('settings.integrations') }}" @if ($activeTab === 'integrations') aria-current="page" @endif>@copy('pages.settings.navigation.integrations')</a>
    <a href="{{ route('settings.features') }}" @if ($activeTab === 'features') aria-current="page" @endif>@copy('pages.settings.navigation.features')</a>
    <a href="{{ route('settings.logs') }}" @if ($activeTab === 'logs') aria-current="page" @endif>@copy('pages.settings.logs.navigation')</a>
    <a href="{{ route('settings.api') }}" @if ($activeTab === 'api') aria-current="page" @endif>@copy('pages.settings.api.title')</a>
</nav>
