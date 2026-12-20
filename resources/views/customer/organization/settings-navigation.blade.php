@php($settingsRoute = $operatorSettings ? 'organizations.settings' : 'customer.organizations.settings')
<nav class="section-nav" aria-label="@copy('pages.customer-portals.organization-settings-sections')" x-data
    x-init="if (['#billing-contact', '#billing-alerts'].includes(window.location.hash) &amp;&amp; new URLSearchParams(window.location.search).get('section') !== 'billing') { const url = new URL(window.location.href); url.searchParams.set('section', 'billing'); window.location.replace(url.href) }">
    <a href="{{ route($settingsRoute, $organization->id) }}"@if ($settingsSection === 'general') aria-current="page"@endif>@copy('pages.features.settings-general')</a>
    <a href="{{ route($settingsRoute, ['organization' => $organization->id, 'section' => 'billing']) }}"@if ($settingsSection === 'billing') aria-current="page"@endif>@copy('pages.customer-portals.billing')</a>
    @if ($hasProvisionedSite)
        <a href="{{ route($settingsRoute, ['organization' => $organization->id, 'section' => 'site-management']) }}"@if ($settingsSection === 'site-management') aria-current="page"@endif>@copy('pages.customer-portals.organization-site-management')</a>
    @endif
</nav>
