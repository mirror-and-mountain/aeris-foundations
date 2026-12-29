<x-mail::message>
# {{ $heading }}

@if (! empty($context['account']))
@copy('messages.alerts.account', ['name' => $context['account'], 'email' => $context['account_email']])


@endif
@if (! empty($context['organization']))
@copy('messages.alerts.organization', ['organization' => $context['organization']])


@endif
@if (! empty($context['site']))
@copy('messages.alerts.site', ['site' => $context['site']])


@endif
@if (! empty($context['environment']))
@copy('messages.alerts.environment', ['environment' => $context['environment']])


@endif
@if (! empty($context['pool']))
@copy('messages.alerts.pool', ['pool' => $context['pool']])


@endif
@if (! empty($context['address']))
@copy('messages.alerts.address', ['address' => $context['address']])


@endif
@if (! empty($context['ends_at']))
@copy('messages.alerts.billing.ends_at', ['value' => $context['ends_at']])


@endif

@copy('messages.alerts.occurred', ['time' => $context['occurred_at']])


@if ($billing)
@copy('messages.alerts.billing.inspect')
@else
@copy('messages.alerts.inspect')
@endif


<x-mail::button :url="$portalUrl">
@copy('messages.alerts.open-portal')
</x-mail::button>

@if ($required)
@copy('messages.alerts.required') [@copy('messages.alerts.manage-required')]({{ $preferencesUrl }})
@else
@copy('messages.alerts.preferences') [@copy('messages.alerts.manage-preferences')]({{ $preferencesUrl }})
@endif
</x-mail::message>
