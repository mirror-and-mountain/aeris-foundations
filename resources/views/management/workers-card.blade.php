@if (auth('management')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
    <section class="card">
        <h2>@copy('management.dashboard.workers')</h2>
        <p>@copy('management.dashboard.worker-connections') {{ $workerCount }}</p>
        <a class="button button-secondary" href="{{ route('workers.index') }}" wire:navigate>@copy('management.dashboard.manage-workers')</a>
    </section>
@endif
