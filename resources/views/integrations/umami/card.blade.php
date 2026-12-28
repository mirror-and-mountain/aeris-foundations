@php($umamiSource = app(\MM\Aeris\Integrations\Umami\Services\Umami::class)->credentials()['source'] ?? null)
<h3><a href="{{ route('settings.integrations.umami') }}">@copy('pages.integrations.umami.title')</a></h3>
<p>{{ $umamiSource !== null ? \MM\Aeris\Support\Copy::text('pages.integrations.index.text-connected') : \MM\Aeris\Support\Copy::text('pages.integrations.index.text-not-connected') }}</p>
<p>@copy('pages.integrations.umami.card')</p>
