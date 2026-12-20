<h3><a href="{{ route('settings.integrations.github') }}">@copy('pages.integrations.github.title')</a></h3>
<p>{{ $integration?->connected() ? \MM\Aeris\Support\Copy::text('pages.integrations.index.text-connected') : \MM\Aeris\Support\Copy::text('pages.integrations.index.text-not-connected') }}</p>
<p>@copy('pages.integrations.github.card')</p>
