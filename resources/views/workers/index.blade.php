@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.workers.index.text-worker-connections'))

@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'workers'])
    <h2 x-data="{ timer: null, init() { this.timer = setInterval(() => { if (!document.hidden) window.location.reload(); }, 60000); }, destroy() { clearInterval(this.timer); } }">@copy('pages.workers.index.text-worker-connections') @include('aeris::guides.trigger', ['guide' => 'workers.index.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.workers.index.text-worker-connections')])</h2>
    <p>@copy('pages.workers.retirement.title') @include('aeris::guides.trigger', ['guide' => 'workers.retirement', 'title' => \MM\Aeris\Support\Copy::text('pages.workers.retirement.title')])</p>
    <a class="button" href="{{ route('workers.create') }}" wire:navigate>@copy('pages.workers.index.a-add-a-worker')</a>
    <a class="button" href="{{ route('workers.bundle.create') }}" wire:navigate>@copy('pages.workers.index.a-build-worker-bundle')</a>
    <div class="card table-scroll">
        <table class="data-table">
            <thead><tr><th scope="col">@copy('pages.workers.index.th-worker')</th><th scope="col">@copy('pages.workers.index.th-status')</th><th scope="col">@copy('pages.workers.index.th-installed-version')</th><th scope="col">@copy('pages.workers.index.th-last-checked')</th><th scope="col">@copy('pages.workers.index.th-server-tags')</th></tr></thead>
            <tbody>
            @forelse ($workers as $worker)
                <tr>
                    <td><a class="site-name" href="{{ route('workers.show', $worker) }}" wire:navigate>{{ $worker->name }}</a><span class="site-meta">{{ $worker->url }}</span>
                        @if ($readyBundle = $readyBundles->get($worker->id))
                            <span class="site-meta"><a href="{{ route('workers.bundle.show', $readyBundle) }}">@copy('pages.workers.show.bundle-download-link')</a> &middot; @copy('pages.workers.show.bundle-download-expires') @include('aeris::workers.time', ['at' => $readyBundle->expires_at])</span>
                        @endif
                    </td>
                    <td><span class="status status-{{ $worker->connectionStatusClass() }}">{{ $worker->connectionStatusLabel() }}</span></td>
                    <td>{{ $worker->installed_version ?? \MM\Aeris\Support\Copy::text('pages.workers.index.text-unknown') }} @if ($worker->update_version)<span class="site-meta">@copy('pages.workers.index.span-update') {{ $worker->update_version }}: <span class="status status-{{ $worker->updateStatusClass() }}">{{ $worker->update_state }}</span></span>@endif</td>
                    <td>@include('aeris::workers.time', ['at' => $worker->checked_at])<span class="site-meta">@copy('pages.workers.index.span-last-reachable') @include('aeris::workers.time', ['at' => $worker->last_seen_at])</span></td>
                    <td>{{ $worker->server_label ?? \MM\Aeris\Support\Copy::text('pages.workers.index.text-not-specified') }} @if ($worker->tags)<span class="site-meta">{{ implode(', ', $worker->tags) }}</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="5">@copy('pages.workers.index.td-no-saved-worker-connections-yet')</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $workers->links() }}
@endsection
