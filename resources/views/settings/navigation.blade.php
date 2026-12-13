<h1>@copy('pages.settings.navigation.title')</h1>
<nav class="section-nav" aria-label="@copy('pages.settings.navigation.sections')">
    @foreach (app(\MM\Aeris\Features\Features::class)->navigation('settings', request()) as $item)
        <a href="{{ $item['href'] }}" @if ($item['current'] || ($item['native'] && $activeTab !== null && $activeTab === $item['id'])) aria-current="page" @endif>{{ $item['label'] }}</a>
    @endforeach
    @foreach (app(\MM\Aeris\Features\Features::class)->all() as $feature)
        @if (($feature->id !== 'aeris.customer-portals' || app(\MM\Aeris\Features\Features::class)->enabled($feature->id)) && app(\MM\Aeris\Features\FeatureSettings::class)->definitions($feature) !== [])
            <a href="{{ route('settings.extensions.edit', $feature->id) }}" @if (request()->routeIs('settings.extensions.*') && request()->route('feature') === $feature->id) aria-current="page" @endif>{{ $feature->title }}</a>
        @endif
    @endforeach
</nav>
