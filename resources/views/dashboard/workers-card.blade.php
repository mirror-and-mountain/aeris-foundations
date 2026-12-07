@if (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
    <section class="card">
        <h2>@copy('pages.dashboard.workers')</h2>
        <p>@copy('pages.dashboard.worker-connections') {{ $workerCount }}</p>
        <a class="button button-secondary" href="{{ route('workers.index') }}" wire:navigate>@copy('pages.dashboard.manage-workers')</a>
    </section>
@endif
