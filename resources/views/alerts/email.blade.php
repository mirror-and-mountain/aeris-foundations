<x-mail::message>
# {{ $heading }}

@if (! empty($context['account']))
@copy('messages.alerts.account', ['name' => $context['account'], 'email' => $context['account_email']])


@endif
@if (! empty($context['site']))
@copy('messages.alerts.site', ['site' => $context['site']])


@endif
@if (! empty($context['environment']))
@copy('messages.alerts.environment', ['environment' => $context['environment']])


@endif

@copy('messages.alerts.occurred', ['time' => $context['occurred_at']])


@copy('messages.alerts.inspect')


<x-mail::button :url="route('sites.index')">
@copy('messages.alerts.open-portal')
</x-mail::button>

@copy('messages.alerts.preferences') [@copy('messages.alerts.manage-preferences')]({{ $preferencesUrl }})
</x-mail::message>
