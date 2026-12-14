<form class="card" method="post" action="{{ route('customer.organizations.ssh.update', $organization->id) }}">
    @csrf @method('PUT')
    <h2>@copy('pages.customer-portals.customer-ssh-policy')</h2>
    <p>@copy('pages.customer-portals.customer-ssh-policy-help')</p>
    <label for="allow_customer_ssh">@copy('pages.customer-portals.customer-ssh-allow')</label>
    <select id="allow_customer_ssh" name="allow_customer_ssh"><option value="0" @selected(! old('allow_customer_ssh', $organization->allow_customer_ssh))>@copy('pages.settings.edit.off')</option><option value="1" @selected(old('allow_customer_ssh', $organization->allow_customer_ssh))>@copy('pages.settings.edit.on')</option></select>
    <button type="submit">@copy('pages.customer-portals.customer-ssh-save-policy')</button>
</form>
<form class="card" method="post" action="{{ route('customer.organizations.vscode.update', $organization->id) }}">
    @csrf @method('PUT')
    <h2>@copy('pages.customer-portals.customer-vscode-policy')</h2>
    <p>@copy('pages.customer-portals.customer-vscode-policy-help')</p>
    <label for="allow_customer_vscode">@copy('pages.customer-portals.customer-vscode-allow')</label>
    <select id="allow_customer_vscode" name="allow_customer_vscode"><option value="0" @selected(! old('allow_customer_vscode', $organization->allow_customer_vscode))>@copy('pages.settings.edit.off')</option><option value="1" @selected(old('allow_customer_vscode', $organization->allow_customer_vscode))>@copy('pages.settings.edit.on')</option></select>
    <button type="submit">@copy('pages.customer-portals.customer-vscode-save-policy')</button>
</form>
@if ($sites->flatMap->environments->contains('ssh_reconcile_pending', true))
    <section class="card"><h2>SSH reconciliation pending</h2><p>Access may still be active until the worker confirms the change. Reconciliation is retried automatically.</p>
        <ul>@foreach ($sites as $site) @foreach ($site->environments->where('ssh_reconcile_pending', true) as $environment)<li><a href="{{ route('customer.sites.show', [$organization->id, $site->id]) }}">{{ $site->title }}</a>: {{ $environment->ssh_reconcile_error }}</li>@endforeach @endforeach</ul>
    </section>
@endif
<form class="card" method="post" action="{{ route('customer.organizations.mfa.update', $organization->id) }}">
    @csrf @method('PATCH')
    <h2>@copy('pages.customer-portals.organization-mfa-title')</h2>
    <p>@copy('pages.customer-portals.organization-mfa-help')</p>
    <label for="require_customer_mfa">@copy('pages.customer-portals.organization-mfa-require')</label>
    <select id="require_customer_mfa" name="require_customer_mfa"><option value="0" @selected(! old('require_customer_mfa', $organization->require_customer_mfa))>@copy('pages.settings.edit.off')</option><option value="1" @selected(old('require_customer_mfa', $organization->require_customer_mfa))>@copy('pages.settings.edit.on')</option></select>
    <label for="current_password">@copy('pages.customer-portals.organization-mfa-password')</label>
    <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
    <button type="submit">@copy('pages.customer-portals.organization-mfa-save')</button>
</form>
