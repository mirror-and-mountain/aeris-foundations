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
@foreach (['invoice', 'amount', 'due_at', 'ends_at', 'card'] as $field)
@if (! empty($context[$field]))
@copy('messages.alerts.billing.'.$field, ['value' => $context[$field]])


@endif
@endforeach

@copy('messages.alerts.occurred', ['time' => $context['occurred_at']])


@if ($billing)
@copy('messages.alerts.billing.inspect')
@else
@copy('messages.alerts.inspect')
@endif


<x-mail::button :url="$portalUrl">
@copy('messages.alerts.open-portal')
</x-mail::button>

@copy('messages.alerts.preferences') [@copy('messages.alerts.manage-preferences')]({{ $preferencesUrl }})
</x-mail::message>
