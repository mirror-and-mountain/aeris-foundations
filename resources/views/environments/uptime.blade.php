<details>
    <summary>@copy('pages.alerts.uptime.title'): {{ \MM\Aeris\Support\Copy::text('pages.alerts.uptime.states.'.\MM\Aeris\Sites\Services\EnvironmentUptime::displayState($environment)) }}</summary>
    <p>@copy('pages.alerts.uptime.description')</p>
    @if ($environment->uptime_enabled && $environment->uptime_error)<p class="notice warning" role="status">{{ $environment->uptime_error }}</p>@endif
    @if ($environment->uptime_enabled && ($environment->uptime_status['checked_at'] ?? null))
        <p class="muted">@copy('pages.alerts.uptime.last-check', ['time' => $environment->uptime_status['checked_at']])</p>
    @endif
    @if ($canManageSites && ! ($customerView ?? false) && ($idle || $environment->uptime_enabled))
        <form method="post" action="{{ route($routePrefix.'.uptime', $parameters) }}">
            @csrf @method('PUT')
            <input type="hidden" name="enabled" value="0">
            <label class="checkbox-label"><input type="checkbox" name="enabled" value="1" @checked($environment->uptime_enabled)> @copy('forms.alerts.enable-uptime')</label>
            <p class="muted">@copy('pages.alerts.uptime.subscriptions')</p>
            <button type="submit">@copy('forms.alerts.save-uptime')</button>
        </form>
    @endif
</details>
