<h3><a href="{{ route('settings.integrations.github') }}">@copy('pages.integrations.github.title')</a></h3>
@include('aeris::integrations.connection-status', ['connected' => $integration?->connected() === true])
<p>@copy('pages.integrations.github.card')</p>
