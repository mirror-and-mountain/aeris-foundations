@php
    $features = app(\MM\Aeris\Features\Features::class);
    $nativeTabs = collect($features->navigation('settings', request()));
@endphp
<h1>@copy('pages.settings.navigation.title')</h1>
<nav class="section-nav" aria-label="@copy('pages.settings.navigation.sections')">
    @foreach ($nativeTabs as $item)
        <a href="{{ $item['href'] }}" @if ($item['current'] || ($item['native'] && $activeTab !== null && $activeTab === $item['id'])) aria-current="page" @endif>{{ $item['label'] }}</a>
    @endforeach
    @foreach ($features->all() as $feature)
        @if (($feature->id !== 'aeris.customer-services' || $features->enabled($feature->id)) && (app(\MM\Aeris\Features\FeatureSettings::class)->definitions($feature) !== [] || collect($feature->serviceTypes)->contains(fn ($type) => $type->settings !== [])))
            <a href="{{ route('settings.extensions.edit', $feature->id) }}" @if (request()->routeIs('settings.extensions.*') && request()->route('feature') === $feature->id) aria-current="page" @endif>{{ $feature->title }}</a>
        @endif
    @endforeach
</nav>
