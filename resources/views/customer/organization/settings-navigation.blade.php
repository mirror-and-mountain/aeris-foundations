@php
    $settingsRoute = $operatorSettings ? 'organizations.settings' : 'customer.organizations.settings';
    $settingsSections = $settingsSections ?? ['general', 'billing', 'notifications', 'site-management'];
@endphp
<nav class="section-nav" aria-label="@copy('pages.customer-portals.organization-settings-sections')" x-data
    x-init="const sections = {'#billing-contact': 'billing', '#notifications': 'notifications', '#operator-notifications': 'notifications'}; const section = sections[window.location.hash]; if (section &amp;&amp; new URLSearchParams(window.location.search).get('section') !== section) { const url = new URL(window.location.href); url.searchParams.set('section', section); window.location.replace(url.href) }">
    <a href="{{ route($settingsRoute, $organization->id) }}"@if ($settingsSection === 'general') aria-current="page"@endif>@copy('pages.features.settings-general')</a>
    @if (in_array('billing', $settingsSections, true))
        <a href="{{ route($settingsRoute, ['organization' => $organization->id, 'section' => 'billing']) }}"@if ($settingsSection === 'billing') aria-current="page"@endif>@copy('pages.customer-portals.billing')</a>
    @endif
    <a href="{{ route($settingsRoute, ['organization' => $organization->id, 'section' => 'notifications']) }}"@if ($settingsSection === 'notifications') aria-current="page"@endif>@copy('pages.alerts.customer-tab')</a>
    @if ($hasProvisionedSite && in_array('site-management', $settingsSections, true))
        <a href="{{ route($settingsRoute, ['organization' => $organization->id, 'section' => 'site-management']) }}"@if ($settingsSection === 'site-management') aria-current="page"@endif>@copy('pages.customer-portals.organization-site-management')</a>
    @endif
</nav>
