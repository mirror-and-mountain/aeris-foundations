@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.worker-pools.title'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'pools'])
    <h2>@copy('pages.worker-pools.title') @include('aeris::guides.trigger', ['guide' => 'workers.pools.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.worker-pools.title')])</h2>
    <p class="notice">@copy('pages.worker-pools.manual-phase')</p>
    <a class="button" href="{{ route('infrastructure.pools.create') }}" wire:navigate>@copy('pages.worker-pools.create')</a>
    <div class="card table-scroll">
        <table class="data-table">
            <thead><tr>
                <th scope="col">@copy('pages.worker-pools.pool')</th>
                <th scope="col">@copy('pages.worker-pools.mode')</th>
                <th scope="col">@copy('pages.worker-pools.inventory')</th>
                <th scope="col">@copy('pages.worker-pools.headroom')</th>
                <th scope="col">@copy('pages.worker-pools.policy')</th>
            </tr></thead>
            <tbody>
                @forelse ($pools as $pool)
                    @php($report = $reports[$pool->id])
                    <tr>
                        <td><a class="site-name" href="{{ route('infrastructure.pools.edit', $pool) }}" wire:navigate>{{ $pool->name }}</a>
                            <span class="site-meta">@copy('pages.worker-pools.plans', ['count' => $pool->plans_count])</span>
                            <a href="{{ route('infrastructure.runs.index', $pool) }}" wire:navigate>@copy('pages.infrastructure-runs.title')</a>
                        </td>
                        <td>{{ $pool->modeLabel() }}</td>
                        <td>@copy('pages.worker-pools.worker-counts', ['total' => $report['workers'], 'ready' => $report['ready'], 'spare' => $report['spare']])</td>
                        <td>@copy('pages.worker-pools.capacity', ['cpu' => $report['cpu_millis'], 'memory' => $report['memory_mb'], 'disk' => $report['disk_mb']])</td>
                        <td>
                            @if (!$pool->enabled)
                                @copy('pages.settings.edit.label-disabled')
                            @elseif ($report['below_target'])
                                <span class="status status-failed">@copy('pages.worker-pools.below-target')</span>
                            @else
                                <span class="status status-ready">@copy('pages.worker-pools.target-met')</span>
                            @endif
                            @if ($report['at_limit'])<span class="site-meta">@copy('pages.worker-pools.at-limit')</span>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">@copy('pages.worker-pools.empty')</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="field-help">@copy('pages.worker-pools.observations')</p>
@endsection
