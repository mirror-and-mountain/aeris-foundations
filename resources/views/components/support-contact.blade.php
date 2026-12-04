@php($supportSettings = \MM\Aeris\Models\PortalSetting::current())
@if ($supportSettings->support_email || $supportSettings->support_url)
    <p>@copy('components.support-contact.p-need-help')
        @if ($supportSettings->support_url)<a href="{{ $supportSettings->support_url }}" target="_blank" rel="noopener noreferrer">@copy('components.support-contact.a-visit-support')</a>{{ $supportSettings->support_email ? \MM\Aeris\Support\Copy::text('components.support-contact.or') : '.' }}@endif
        @if ($supportSettings->support_email)@copy('components.support-contact.p-email') <a href="mailto:{{ $supportSettings->support_email }}">{{ $supportSettings->support_email }}</a>.@endif
    </p>
@else
    <p class="muted">@copy('common.notices.support-unavailable')</p>
@endif
