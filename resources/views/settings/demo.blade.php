@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.settings.demo.title'))

@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'demo'])
    <h2>@copy('pages.settings.demo.title')</h2>
    <p class="notice">@copy('pages.settings.edit.demo-site-incomplete')</p>
    @if ($source)
        <p>@copy('pages.settings.demo.source'): <a href="{{ route('sites.show', $source) }}">{{ $source->title }}</a></p>
    @else
        <livewire:create-local-site-form :demo-source="true" />
    @endif
    <form class="card" method="post" action="{{ route('settings.demo.update') }}">
        @csrf
        @method('PUT')
        <label for="demo_lifetime_seconds">@copy('pages.settings.demo.lifetime')</label>
        <input id="demo_lifetime_seconds" name="demo_lifetime_seconds" type="number" min="1" max="9223372036" value="{{ old('demo_lifetime_seconds', $settings->demo_lifetime_seconds ?? 3600) }}" required>
        <label for="demo_reset_tables">@copy('pages.settings.demo.tables')</label>
        <p class="muted">@copy('pages.settings.demo.tables-help')</p>
        <textarea id="demo_reset_tables" name="demo_reset_tables" rows="8">{{ old('demo_reset_tables', implode("\n", $settings->demo_reset_tables ?? [])) }}</textarea>
        <button class="button" type="submit">@copy('pages.settings.edit.button-save-settings')</button>
    </form>
@endsection
