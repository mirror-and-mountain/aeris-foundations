<h3><a href="{{ route('settings.integrations.umami') }}">@copy('pages.integrations.umami.title')</a></h3>
@include('aeris::integrations.connection-status', ['connected' => app(\MM\Aeris\Integrations\Umami\Services\Umami::class)->configured()])
<p>@copy('pages.integrations.umami.card')</p>
