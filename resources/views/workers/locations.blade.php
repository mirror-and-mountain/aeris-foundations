@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.locations.title'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'locations'])
    <h2>@copy('pages.locations.title') @include('aeris::guides.trigger', ['guide' => 'workers.locations.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.locations.title')])</h2>
    <div class="card table-scroll">
        <table class="data-table">
            <thead><tr>
                <th scope="col">@copy('pages.locations.name')</th>
                <th scope="col">@copy('pages.locations.connectors')</th>
                <th scope="col">@copy('pages.locations.pools')</th>
                <th scope="col">@copy('pages.locations.plans')</th>
                <th scope="col"><span class="sr-only">@copy('pages.locations.actions')</span></th>
            </tr></thead>
            <tbody>
                @forelse ($locations as $location)
                    @php($counts = $usage[$location->id])
                    <tr>
                        <td>
                            <form method="POST" action="{{ route('infrastructure.locations.update', $location) }}" class="flex flex-wrap items-center gap-2">
                                @csrf
                                @method('PUT')
                                <label class="sr-only" for="location-{{ $location->id }}">@copy('pages.locations.name')</label>
                                <input id="location-{{ $location->id }}" name="name" value="{{ $location->name }}" maxlength="100" required>
                                <button type="submit" class="button-secondary">@copy('pages.locations.rename')</button>
                            </form>
                        </td>
                        <td><a href="{{ route('settings.integrations.github') }}">{{ $counts['connectors'] }}</a></td>
                        <td><a href="{{ route('infrastructure.pools.index') }}" wire:navigate>{{ $counts['pools'] }}</a></td>
                        <td><a href="{{ route('customer-plans.index', ['serviceType' => \MM\Aeris\CustomerPortal\ServiceTypes\WordPressHosting::ID]) }}" wire:navigate>{{ $counts['plans'] }}</a></td>
                        <td>
                            @if (array_sum($counts) === 0)
                                <form method="POST" action="{{ route('infrastructure.locations.destroy', $location) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="button-danger">@copy('pages.locations.delete')</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">@copy('pages.locations.empty')</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <form class="card" method="POST" action="{{ route('infrastructure.locations.store') }}">
        @csrf
        <label for="location-new">@copy('pages.locations.add-label')</label>
        <div class="flex flex-wrap items-center gap-2">
            <input id="location-new" name="name" value="{{ old('name') }}" maxlength="100" placeholder="@copy('pages.locations.placeholder')" required>
            <button type="submit">@copy('pages.locations.add')</button>
        </div>
    </form>
@endsection
