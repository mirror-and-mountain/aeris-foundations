@extends('aeris::sites.layout')

@section('title', 'Worker connections')

@section('content')
    <h1>Worker connections</h1>
    <p class="muted" x-data="{ timer: null, init() { this.timer = setInterval(() => { if (!document.hidden) window.location.reload(); }, 60000); }, destroy() { clearInterval(this.timer); } }">Worker status is checked automatically in the background. This list refreshes each minute while visible. Select a worker for connection details, Cloudflare or updates. Registration alone does not establish connectivity; checks older than five minutes are unknown. If checks stop, inspect the scheduler and queue backlog.</p>
    <a class="button" href="{{ route('workers.create') }}" wire:navigate>Add a worker</a>
    <a class="button" href="{{ route('workers.bundle.create') }}" wire:navigate>Build worker bundle</a>
    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <div class="card table-scroll">
        <table class="site-table">
            <thead><tr><th scope="col">Worker</th><th scope="col">Status</th><th scope="col">Installed version</th><th scope="col">Last checked</th><th scope="col">Server / tags</th></tr></thead>
            <tbody>
            @forelse ($workers as $worker)
                <tr>
                    <td><a class="site-name" href="{{ route('workers.show', $worker) }}" wire:navigate>{{ $worker->name }}</a><span class="site-meta">{{ $worker->url }}</span></td>
                    <td><span class="status status-{{ $worker->connectionStatusClass() }}">{{ $worker->connectionStatusLabel() }}</span></td>
                    <td>{{ $worker->installed_version ?? 'Unknown' }} @if ($worker->update_version)<span class="site-meta">Update {{ $worker->update_version }}: <span class="status status-{{ $worker->updateStatusClass() }}">{{ $worker->update_state }}</span></span>@endif</td>
                    <td>@include('aeris::workers.time', ['at' => $worker->checked_at])<span class="site-meta">Last reachable: @include('aeris::workers.time', ['at' => $worker->last_seen_at])</span></td>
                    <td>{{ $worker->server_label ?? 'Not specified' }} @if ($worker->tags)<span class="site-meta">{{ implode(', ', $worker->tags) }}</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="5">No saved worker connections yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $workers->links() }}
@endsection
