@php
    $operatorSettings = $operatorSettings ?? false;
    $hasProvisionedSite = $sites->contains(fn ($site) => $site->hasProvisionedEnvironment());
    $settingsSection = $operatorSettings ? 'all' : request()->query('section', 'general');
    if (! in_array($settingsSection, ['all', 'general', 'billing', 'site-management'], true)
        || (! $operatorSettings && ($settingsSection === 'all' || ($settingsSection === 'site-management' && ! $hasProvisionedSite)))) {
        $settingsSection = 'general';
    }
@endphp
@unless ($operatorSettings)
<nav class="section-nav" aria-label="@copy('pages.customer-portals.organization-settings-sections')" x-data
    x-init="if (['#billing-contact', '#billing-alerts'].includes(window.location.hash) &amp;&amp; new URLSearchParams(window.location.search).get('section') !== 'billing') { const url = new URL(window.location.href); url.searchParams.set('section', 'billing'); window.location.replace(url.href) }">
    <a href="{{ route('customer.organizations.settings', $organization->id) }}"@if ($settingsSection === 'general') aria-current="page"@endif>@copy('pages.features.settings-general')</a>
    <a href="{{ route('customer.organizations.settings', ['organization' => $organization->id, 'section' => 'billing']) }}"@if ($settingsSection === 'billing') aria-current="page"@endif>@copy('pages.customer-portals.billing')</a>
    @if ($hasProvisionedSite)
        <a href="{{ route('customer.organizations.settings', ['organization' => $organization->id, 'section' => 'site-management']) }}"@if ($settingsSection === 'site-management') aria-current="page"@endif>@copy('pages.customer-portals.organization-site-management')</a>
    @endif
</nav>
@endunless
@unless ($operatorSettings ?? false)
@if ($hasProvisionedSite && $settingsSection === 'site-management')
<form class="card" method="post" action="{{ route('customer.organizations.ssh.update', $organization->id) }}">
    @csrf @method('PUT')
    <h2>@copy('pages.customer-portals.wordpress-ssh-access')</h2>
    <p>@copy('pages.customer-portals.customer-ssh-policy-help')</p>
    <label for="allow_customer_ssh">@copy('pages.customer-portals.customer-ssh-allow')</label>
    <select id="allow_customer_ssh" name="allow_customer_ssh"><option value="0" @selected(! old('allow_customer_ssh', $organization->allow_customer_ssh))>@copy('pages.settings.edit.off')</option><option value="1" @selected(old('allow_customer_ssh', $organization->allow_customer_ssh))>@copy('pages.settings.edit.on')</option></select>
    <button type="submit">@copy('pages.customer-portals.customer-ssh-save-policy')</button>
</form>
<form class="card" method="post" action="{{ route('customer.organizations.vscode.update', $organization->id) }}">
    @csrf @method('PUT')
    <h2>@copy('pages.customer-portals.wordpress-vscode-access')</h2>
    <p>@copy('pages.customer-portals.customer-vscode-policy-help')</p>
    <label for="allow_customer_vscode">@copy('pages.customer-portals.customer-vscode-allow')</label>
    <select id="allow_customer_vscode" name="allow_customer_vscode"><option value="0" @selected(! old('allow_customer_vscode', $organization->allow_customer_vscode))>@copy('pages.settings.edit.off')</option><option value="1" @selected(old('allow_customer_vscode', $organization->allow_customer_vscode))>@copy('pages.settings.edit.on')</option></select>
    <button type="submit">@copy('pages.customer-portals.customer-vscode-save-policy')</button>
</form>
@endif
@if (($settingsSection === 'site-management' || ($settingsSection === 'general' && ! $hasProvisionedSite)) && $sites->flatMap->environments->contains('ssh_reconcile_pending', true))
    <section class="card"><h2>SSH reconciliation pending</h2><p>Access may still be active until the worker confirms the change. Reconciliation is retried automatically.</p>
        <ul>@foreach ($sites as $site) @foreach ($site->environments->where('ssh_reconcile_pending', true) as $environment)<li><a href="{{ route('customer.sites.show', [$organization->id, $site->id]) }}">{{ $site->title }}</a>: {{ $environment->ssh_reconcile_error }}</li>@endforeach @endforeach</ul>
    </section>
@endif
@endunless
@if (in_array($settingsSection, ['all', 'general'], true))
<form class="card" method="post" action="{{ route(($operatorSettings ?? false) ? 'organizations.customer-mfa.update' : 'customer.organizations.mfa.update', $organization->id) }}">
    @csrf @method('PATCH')
    <h2>@copy('pages.customer-portals.organization-mfa-title')</h2>
    <p>@copy('pages.customer-portals.organization-mfa-help')</p>
    <label for="require_customer_mfa">@copy('pages.customer-portals.organization-mfa-require')</label>
    <select id="require_customer_mfa" name="require_customer_mfa"><option value="0" @selected(! old('require_customer_mfa', $organization->require_customer_mfa))>@copy('pages.settings.edit.off')</option><option value="1" @selected(old('require_customer_mfa', $organization->require_customer_mfa))>@copy('pages.settings.edit.on')</option></select>
    <label for="current_password">@copy('pages.customer-portals.organization-mfa-password')</label>
    <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
    <button type="submit">@copy('pages.customer-portals.organization-mfa-save')</button>
</form>
@endif
@if (in_array($settingsSection, ['all', 'billing'], true))
<form class="card" id="billing-contact" method="post" action="{{ route(($operatorSettings ?? false) ? 'organizations.customer-billing-contact.update' : 'customer.billing.contact.update', $organization->id) }}">
    @csrf @method('PUT')
    <h2>@copy('pages.customer-portals.billing-contact')</h2>
    <p class="muted">@copy('pages.customer-portals.billing-contact-help')</p>
    @if ($billingContactPending)<p class="notice warning">@copy('pages.customer-portals.billing-contact-pending')</p>@endif
    <div class="form-grid grid-cols-1 items-start sm:grid-cols-2">
        @foreach ([
            'billing_name' => ['billing-name', 'text', 100, 'name', true],
            'billing_email' => ['billing-email', 'email', 254, 'email', true],
            'billing_address_line1' => ['billing-address-line1', 'text', 200, 'address-line1', false],
            'billing_address_line2' => ['billing-address-line2', 'text', 200, 'address-line2', false],
            'billing_city' => ['billing-city', 'text', 100, 'address-level2', false],
            'billing_state' => ['billing-state', 'text', 100, 'address-level1', false],
            'billing_postal_code' => ['billing-postal-code', 'text', 20, 'postal-code', false],
            'billing_country' => ['billing-country', 'text', 2, 'country', false],
        ] as $field => [$label, $type, $max, $autocomplete, $required])
            <div>
                <label for="{{ $field }}">{{ \MM\Aeris\Support\Copy::text('pages.customer-portals.'.$label) }}</label>
                <input id="{{ $field }}" name="{{ $field }}" type="{{ $type }}" maxlength="{{ $max }}" autocomplete="{{ $autocomplete }}"
                    value="{{ old($field, $organization->{$field}) }}" @required($required)
                    @if ($field === 'billing_country') aria-describedby="billing-country-help" @endif>
                @if ($field === 'billing_country')<p class="muted" id="billing-country-help">@copy('pages.customer-portals.billing-country-help')</p>@endif
                @error($field)<p class="error" role="alert">{{ $message }}</p>@enderror
            </div>
        @endforeach
    </div>
    <button type="submit">@copy('pages.customer-portals.billing-contact-save')</button>
</form>
@php($selectedBillingEvents = old('events', $billingAlertEvents))
<form id="billing-alerts" class="card" method="post" action="{{ route(($operatorSettings ?? false) ? 'organizations.customer-billing-alerts.update' : 'customer.alerts.update', $organization->id) }}">
    @csrf @method('PUT')
    <h2>@copy('pages.alerts.billing-title')</h2>
    <p>@copy('pages.alerts.explicit-recipient-description')</p>
    <p class="muted">@copy('pages.alerts.billing-description')</p>
    <label for="alert-recipients">@copy('forms.alerts.recipients')</label>
    <textarea id="alert-recipients" name="recipients" rows="3">{{ old('recipients', implode("\n", $billingAlertRecipients)) }}</textarea>
    <p class="muted">@copy('forms.alerts.recipients-help')</p>
    <fieldset>
        <legend>@copy('forms.alerts.billing')</legend>
        <div class="form-grid items-start">
            @foreach (\MM\Aeris\Alerts\AlertType::billingEvents() as $type)
                <label class="checkbox-label">
                    <input type="checkbox" name="events[]" value="{{ $type->value }}" @checked(is_array($selectedBillingEvents) && in_array($type->value, $selectedBillingEvents, true))>
                    {{ $type->label() }}
                </label>
            @endforeach
        </div>
    </fieldset>
    <p class="muted">@copy('pages.alerts.billing-site-alerts-note')</p>
    <button type="submit">@copy('forms.alerts.save')</button>
</form>
@endif
