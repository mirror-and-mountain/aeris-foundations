@php($pending = ! in_array($deployment->state, ['configured', 'running'], true))
@php($erroredRoutes = $deployment->routes->where('state', 'error')->count())
@if ($health === 'missing')
    <p class="notice warning">@copy('pages.integrations.cloudflare.tunnel-missing-help')</p>
    <p>@copy('pages.integrations.cloudflare.tunnel-replace-help')</p>
@elseif ($pending)
    <p class="notice warning">@copy('pages.integrations.cloudflare.tunnel-fix-help.'.$deployment->state)</p>
    @if ($deployment->error)<p>{{ $deployment->error }}</p>@endif
@elseif ($deployment->error)
    <p class="notice warning">{{ $deployment->error }}</p>
@elseif ($erroredRoutes > 0)
    <p class="notice warning">@copy('pages.integrations.cloudflare.routes-need-attention', ['count' => $erroredRoutes])</p>
@endif
@if (\MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting::needsFix($deployment, $health))
    @php($label = \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-'.($health === 'missing' && ! $pending ? 'replace' : 'fix').'-tunnel'))
    <form method="post" action="{{ route('integrations.cloudflare.tunnels.repair', $deployment) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
        @csrf
        <button type="submit" class="button" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-repairing-tunnel')) : @js($label)">{{ $label }}</button>
    </form>
@elseif ($pending)
    <p class="muted">@copy('pages.integrations.cloudflare.tunnel-fix-wait')</p>
@endif
