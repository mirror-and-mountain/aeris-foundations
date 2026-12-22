@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.worker-pools.title'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'pools'])
    <h2>@copy('pages.worker-pools.title') @include('aeris::guides.trigger', ['guide' => 'workers.pools.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.worker-pools.title')])</h2>
    @if ($sizes->isEmpty() || $locations->isEmpty())
        <p class="notice">@copy('pages.worker-pools.prerequisites')
            <a href="{{ route('infrastructure.locations.index') }}" wire:navigate>@copy('pages.locations.title')</a> ·
            <a href="{{ route('infrastructure.provider-sizes') }}" wire:navigate>@copy('pages.provider-sizes.title')</a></p>
    @else
        @php($poolsBySize = $pools->groupBy('provider_size_id')->map(fn ($group) => $group->keyBy('location_id')))
        @foreach ($sizes as $size)
            <section aria-labelledby="pool-size-{{ $size->id }}">
                <h3 id="pool-size-{{ $size->id }}">{{ $size->name }}</h3>
                <span class="tag">@copy('pages.worker-pools.server-types.'.$size->usage)</span>
                <span class="site-meta">{{ $size->provider }} · {{ $size->cpu_cores }} vCPU · {{ $size->memory_gb }} GB · {{ $size->storage_gb }} GB</span>
                <div class="card-grid">
                    @foreach ($locations as $location)
                        @php($pool = $poolsBySize->get($size->id)?->get($location->id))
                        <article class="card" aria-labelledby="pool-location-{{ $size->id }}-{{ $location->id }}">
                            <h4 id="pool-location-{{ $size->id }}-{{ $location->id }}">{{ $location->name }}</h4>
                            @if ($pool)
                                @php($report = $reports[$pool->id])
                                <a href="{{ route('infrastructure.pools.edit', $pool) }}" wire:navigate>{{ $pool->name }}</a>
                                @if (! $pool->enabled)
                                    <span class="status">@copy('pages.settings.edit.label-disabled')</span>
                                @elseif ($report['below_target'])
                                    <span class="status status-failed">@copy('pages.worker-pools.below-target')</span>
                                @else
                                    <span class="status status-ready">@copy('pages.worker-pools.target-met')</span>
                                @endif
                                <span class="site-meta">@copy('pages.worker-pools.worker-counts', ['total' => $report['workers'], 'ready' => $report['ready'], 'spare' => $report['spare']])</span>
                                @if ($pool->mode === 'shared')
                                    <span class="site-meta">@copy('pages.worker-pools.capacity', ['cpu' => $report['cpu_millis'], 'memory' => $report['memory_mb'], 'disk' => $report['disk_mb']])</span>
                                @endif
                                <span class="site-meta">@copy('pages.worker-pools.plans', ['count' => $plans[$pool->id]])
                                    @if ($pool->automatic_profile_id) · @copy('pages.worker-pools.automatic-on') @endif
                                    @if ($report['at_limit']) · @copy('pages.worker-pools.at-limit') @endif</span>
                                <a href="{{ route('infrastructure.runs.index', $pool) }}" wire:navigate>@copy('pages.infrastructure-runs.title')</a>
                            @else
                                <a class="button-secondary" href="{{ route('infrastructure.pools.create', ['provider_size_id' => $size->id, 'location_id' => $location->id]) }}" wire:navigate>@copy('pages.worker-pools.add-here')</a>
                            @endif
                        </article>
                    @endforeach
                </div>
            </section>
        @endforeach
    @endif
@endsection
