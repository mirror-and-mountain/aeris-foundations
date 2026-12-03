@php($supportSettings = \MM\Aeris\Models\PortalSetting::current())
@if ($supportSettings->support_email || $supportSettings->support_url)
    <p>Need help?
        @if ($supportSettings->support_url)<a href="{{ $supportSettings->support_url }}" target="_blank" rel="noopener noreferrer">Visit support</a>{{ $supportSettings->support_email ? ' or' : '.' }}@endif
        @if ($supportSettings->support_email)Email <a href="mailto:{{ $supportSettings->support_email }}">{{ $supportSettings->support_email }}</a>.@endif
    </p>
@else
    <p>Please contact your portal administrator for help.</p>
@endif
