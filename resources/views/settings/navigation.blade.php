<h1>@copy('settings.navigation-redesign.title')</h1>
<nav class="section-nav" aria-label="@copy('settings.navigation-redesign.sections')">
    <a href="{{ route('settings.edit') }}" @if ($activeTab === 'general') aria-current="page" @endif>@copy('settings.navigation-redesign.general')</a>
    <a href="{{ route('settings.integrations') }}" @if ($activeTab === 'integrations') aria-current="page" @endif>@copy('settings.navigation-redesign.integrations')</a>
    <a href="{{ route('settings.features') }}" @if ($activeTab === 'features') aria-current="page" @endif>@copy('settings.navigation-redesign.features')</a>
</nav>
