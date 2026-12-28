@extends('aeris::layouts.app')

@section('title', $organization->name)

@section('content')
    @php
        $canManageInfrastructure = auth('web')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin;
    @endphp
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('organizations.index') }}">@copy('pages.organizations.show.organizations')</a> / <span aria-current="page">{{ $organization->name }}</span></nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::organizations.navigation')

    @if (request()->routeIs('organizations.show'))
    <h2>@copy('pages.organizations.show.sites-and-environments')</h2>
    <div class="mb-4 flex flex-wrap gap-2">
        @if (app(\MM\Aeris\Features\Features::class)->enabled('aeris.web-hosting'))
            <a class="button" href="{{ route('organizations.sites.create', $organization) }}">@copy('pages.organizations.show.create-a-site')</a>
        @endif
        @include('aeris::customer.partials.provision-buttons', ['inline' => true])
    </div>
    @include('aeris::sites.partials.organization-table', ['siteTableMode' => 'management'])
    <x-aeris::cards name="organization" :organization="$organization" />
    @endif
    @if (request()->routeIs('organizations.users'))
        <h2>@copy('pages.customer-portals.operator-customers')</h2>
        <div class="card table-scroll"><table class="data-table">
            <thead><tr><th scope="col">@copy('pages.customer-portals.operator-user')</th><th scope="col">@copy('pages.customer-portals.email')</th><th scope="col">@copy('pages.customer-portals.role')</th><th scope="col">@copy('pages.customer-portals.sites')</th></tr></thead>
            <tbody>
                @forelse ($customerMembers as $member)
                    <tr><td>
                        @if (auth('web')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
                            <a href="{{ route('management.customers.edit', $member->user->id) }}">{{ $member->user->name }}</a>
                        @else
                            <a href="{{ route('organizations.users.customer', [$organization, $member->user->id]) }}">{{ $member->user->name }}</a>
                        @endif
                    </td><td>{{ $member->user->email }}</td><td>{{ match ($member->role) { 'owner' => \MM\Aeris\Support\Copy::text('pages.customer-portals.owner'), 'site_admin' => \MM\Aeris\Support\Copy::text('pages.customer-portals.site-administrator'), default => \MM\Aeris\Support\Copy::text('pages.customer-portals.reader') } }}</td><td>{{ $member->sites->pluck('title')->join(', ') ?: '—' }}</td></tr>
                @empty <tr><td colspan="4">@copy('pages.customer-portals.operator-customer-empty')</td></tr> @endforelse
            </tbody>
        </table></div>
        <h2>@copy('pages.customer-portals.operator-invitations')</h2>
        <div class="card table-scroll"><table class="data-table">
            <thead><tr><th scope="col">@copy('pages.customer-portals.email')</th><th scope="col">@copy('pages.customer-portals.role')</th><th scope="col">@copy('pages.customer-portals.operator-invitation-expires')</th><th scope="col">@copy('pages.customer-portals.actions')</th></tr></thead>
            <tbody>
                @forelse ($customerInvitations as $invitation)
                    <tr><td>{{ $invitation->email }}</td><td>{{ match ($invitation->role) { 'owner' => \MM\Aeris\Support\Copy::text('pages.customer-portals.owner'), 'site_admin' => \MM\Aeris\Support\Copy::text('pages.customer-portals.site-administrator'), default => \MM\Aeris\Support\Copy::text('pages.customer-portals.reader') } }}</td><td>{{ $invitation->expires_at->format('Y-m-d H:i') }}</td>
                        <td><div class="action-bar">
                            <form method="post" action="{{ route('organizations.users.invitations.resend', [$organization, $invitation->id]) }}">@csrf
                                <x-aeris::icon-action icon="refresh" type="submit" :label="\MM\Aeris\Support\Copy::text('pages.customer-portals.operator-invitation-resend', ['email' => $invitation->email])" />
                            </form>
                            <form method="post" action="{{ route('organizations.users.invitations.cancel', [$organization, $invitation->id]) }}">@csrf @method('DELETE')
                                <x-aeris::icon-action icon="delete" type="submit" :danger="true" :label="\MM\Aeris\Support\Copy::text('pages.customer-portals.operator-invitation-cancel', ['email' => $invitation->email])" />
                            </form>
                        </div></td>
                    </tr>
                @empty <tr><td colspan="4">@copy('pages.customer-portals.operator-invitations-empty')</td></tr> @endforelse
            </tbody>
        </table></div>
        <form class="card" method="post" action="{{ route('organizations.users.store', $organization) }}" x-data="{ role: @js(old('role', 'reader')) }">
            @csrf
            <h2>@copy('pages.customer-portals.operator-customer-add')</h2>
            <p>@copy('pages.customer-portals.operator-customer-help')</p>
            <label for="customer-email">@copy('pages.customer-portals.email')</label>
            <input id="customer-email" name="email" type="email" maxlength="254" value="{{ old('email') }}" required>
            <label for="customer-role">@copy('pages.customer-portals.role')</label>
            <select id="customer-role" name="role" x-model="role"><option value="reader">@copy('pages.customer-portals.reader')</option><option value="owner">@copy('pages.customer-portals.owner')</option><option value="site_admin">@copy('pages.customer-portals.site-administrator')</option></select>
            <fieldset :disabled="role !== 'site_admin'"><legend>@copy('pages.customer-portals.site-assignments')</legend>
                @foreach ($sites as $site)<label class="checkbox-label"><input type="checkbox" name="site_ids[]" value="{{ $site->id }}" @checked(is_array(old('site_ids')) && in_array($site->id, old('site_ids')))> {{ $site->title }}</label>@endforeach
            </fieldset>
            <button type="submit">@copy('pages.customer-portals.operator-customer-submit')</button>
        </form>
    @endif

    @if (request()->routeIs('organizations.settings'))
    @php
        $customerSettings = \MM\Aeris\Portal\Models\PortalSetting::current()->customer_portals_enabled;
        $hasProvisionedSite = $sites->contains(fn ($site) => $site->hasProvisionedEnvironment());
        $operatorNotificationTypes = \MM\Aeris\Alerts\AlertType::environments();
        $settingsSections = $customerSettings ? ['general', 'billing', 'notifications', 'site-management']
            : ($operatorNotificationTypes !== [] ? ['general', 'notifications'] : ['general']);
        $settingsSection = request()->query('section', 'general');
        if (! in_array($settingsSection, $settingsSections, true)
            || ($settingsSection === 'site-management' && ! $hasProvisionedSite)) {
            $settingsSection = 'general';
        }
    @endphp
    @if (count($settingsSections) > 1)
        @include('aeris::customer.organization.settings-navigation', ['operatorSettings' => true])
    @endif
    @if ($settingsSection === 'notifications' && $operatorNotificationTypes !== [])
    @include('aeris::alerts.preferences', [
        'alertId' => 'operator-notifications',
        'alertAction' => route('organizations.operator-alerts.update', $organization->id),
        'alertTitle' => \MM\Aeris\Support\Copy::text('pages.alerts.operator-organization-title'),
        'alertDescription' => \MM\Aeris\Support\Copy::text('pages.alerts.operator-organization-description'),
        'alertRecipients' => $operatorNotificationRecipients,
        'alertSelection' => $operatorNotificationEvents,
        'alertOptional' => $operatorNotificationTypes,
    ])
    @endif
    @if ($settingsSection === 'general')
    <form class="card" method="post" action="{{ route('organizations.details.update', $organization) }}">
        @csrf @method('PUT')
        <h2>@copy('pages.organizations.show.organization-details')</h2>
        <label for="name">@copy('pages.organizations.show.name')</label>
        <input id="name" name="name" maxlength="255" value="{{ old('name', $organization->name) }}" required>
        <label for="slug">@copy('pages.organizations.show.slug')</label>
        <input id="slug" name="slug" maxlength="63" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="{{ old('slug', $organization->slug) }}" required>
        @include('aeris::forms.fields', ['form' => 'organization', 'operation' => 'update', 'record' => $organization])
        <button class="button" type="submit">@copy('pages.organizations.show.save-details')</button>
    </form>
    @endif
    @if ($customerSettings && $hasProvisionedSite && $settingsSection === 'site-management')
    <form class="card" method="post" action="{{ route('organizations.customer-ssh.update', $organization) }}">
        @csrf @method('PUT')
        <h2>@copy('pages.customer-portals.customer-ssh-policy') @include('aeris::guides.trigger', ['guide' => 'customer.ssh', 'title' => \MM\Aeris\Support\Copy::text('pages.customer-portals.customer-ssh-policy')])</h2>
        <p>@copy('pages.customer-portals.customer-ssh-policy-help')</p>
        <label for="allow_customer_ssh">@copy('pages.customer-portals.customer-ssh-allow')</label>
        <select id="allow_customer_ssh" name="allow_customer_ssh"><option value="0" @selected(! $organization->allow_customer_ssh)>Off</option><option value="1" @selected($organization->allow_customer_ssh)>On</option></select>
        <button type="submit">@copy('pages.customer-portals.customer-ssh-save-policy')</button>
    </form>
    <form class="card" method="post" action="{{ route('organizations.customer-vscode.update', $organization) }}">
        @csrf @method('PUT')
        <h2>@copy('pages.customer-portals.customer-vscode-policy')</h2>
        <p>@copy('pages.customer-portals.customer-vscode-policy-help')</p>
        <label for="allow_customer_vscode">@copy('pages.customer-portals.customer-vscode-allow')</label>
        <select id="allow_customer_vscode" name="allow_customer_vscode"><option value="0" @selected(! $organization->allow_customer_vscode)>@copy('pages.settings.edit.off')</option><option value="1" @selected($organization->allow_customer_vscode)>@copy('pages.settings.edit.on')</option></select>
        <button type="submit">@copy('pages.customer-portals.customer-vscode-save-policy')</button>
    </form>
    @endif
    @if ($sshPending->isNotEmpty() && (! $customerSettings || $settingsSection === 'site-management' || ($settingsSection === 'general' && ! $hasProvisionedSite)))
        <section class="card"><h2>SSH reconciliation pending</h2>
            <p>Access may still be active until the worker confirms the change. Reconciliation is retried automatically.</p>
            <ul>@foreach ($sshPending as $environment)<li><a href="{{ route('organizations.sites.show', [$organization->id, $environment->site_id]) }}">{{ $environment->site->title }}</a>: {{ $environment->ssh_reconcile_error }}</li>@endforeach</ul>
        </section>
    @endif
    @if ($customerSettings)
        @include('aeris::customer.organization.settings', ['operatorSettings' => true])
    @endif
    @if ($settingsSection === 'general')
    <form class="card" method="post" action="{{ route('organizations.destroy', $organization) }}">
        @csrf @method('DELETE')
        <h2>@copy('pages.organizations.show.delete-organization')</h2>
        <p>@copy('pages.organizations.show.sites-domains-and-worker-assignments-must-be')</p>
        <label for="confirmation">@copy('pages.organizations.show.type') {{ $organization->slug }} @copy('pages.organizations.show.to-confirm')</label>
        <input id="confirmation" name="confirmation" required>
        <button class="button-danger" type="submit">@copy('pages.organizations.show.delete-organization')</button>
    </form>
    @endif
    @endif

    @if ($canManageInfrastructure && request()->routeIs('organizations.workers'))
    <h2>@copy('pages.organizations.show.assigned-workers') @include('aeris::guides.trigger', ['guide' => 'organizations.show.assigned-workers', 'title' => \MM\Aeris\Support\Copy::text('pages.organizations.show.assigned-workers')])</h2>

    <div class="card table-scroll">
        <table class="data-table">
            <thead><tr><th scope="col">@copy('pages.organizations.show.worker')</th><th scope="col">@copy('pages.organizations.show.server')</th><th scope="col">@copy('pages.organizations.show.actions')</th></tr></thead>
            <tbody>
            @forelse ($workerAssignments as $assignment)
                <tr>
                    <td>
                        @if ($assignment->workerConnection)
                            <a class="site-name" href="{{ route('workers.show', $assignment->workerConnection) }}">{{ $assignment->workerConnection->name }}</a>
                        @else
                            @copy('pages.organizations.show.missing-worker-connection') {{ $assignment->worker_connection_id }}
                        @endif
                    </td>
                    <td>{{ $assignment->workerConnection?->server_label ?? \MM\Aeris\Support\Copy::text('pages.organizations.show.not-specified') }}</td>
                    <td x-data="{busy:false}">
                        @if (in_array($assignment->worker_connection_id, $workersInUse))
                            <button type="button" class="button-secondary worker-assignment-remove" disabled aria-label="@copy('pages.organizations.show.remove-worker-assignment')" aria-describedby="worker-in-use-{{ $assignment->id }}">×</button>
                            <span id="worker-in-use-{{ $assignment->id }}">@copy('pages.organizations.show.worker-in-use')</span>
                        @else
                            <button type="button" class="button-secondary worker-assignment-remove" aria-label="@copy('pages.organizations.show.remove-worker-assignment')" x-on:click="$refs.removeWorker.showModal()">×</button>
                            <x-aeris::modal class="dialog-sm" x-ref="removeWorker" aria-labelledby="remove-worker-heading-{{ $assignment->id }}" x-on:cancel="if(busy) $event.preventDefault()">
                                <div class="dialog-header">
                                    <h3 id="remove-worker-heading-{{ $assignment->id }}">@copy('pages.organizations.show.remove-worker-assignment')</h3>
                                    <button type="button" class="dialog-close" aria-label="@copy('pages.shared.notices.close')" x-on:click="$refs.removeWorker.close()" :disabled="busy">×</button>
                                </div>
                                <p>@copy('pages.organizations.show.confirm-remove-worker-assignment') {{ $assignment->workerConnection?->name ?? $assignment->worker_connection_id }}?</p>
                                <form method="post" action="{{ route('organizations.workers.destroy', [$organization, $assignment->worker_connection_id]) }}" x-on:submit="if(busy) $event.preventDefault(); else busy = true">
                                    @csrf @method('DELETE')
                                    <input type="hidden" name="confirmation" value="1">
                                    <div class="dialog-actions">
                                        <button type="button" class="button-secondary" x-on:click="$refs.removeWorker.close()" :disabled="busy" autofocus>@copy('pages.shared.notices.close')</button>
                                        <button type="submit" class="button-danger" :disabled="busy">@copy('pages.organizations.show.remove-worker-assignment')</button>
                                    </div>
                                </form>
                            </x-aeris::modal>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="3">@copy('pages.organizations.show.no-workers-assigned')</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <form class="card" method="post" action="{{ route('organizations.workers.store', $organization) }}">
        @csrf
        <label for="worker_connection_id">@copy('pages.organizations.show.assign-a-saved-worker')</label>
        <select id="worker_connection_id" name="worker_connection_id" required>
            <option value="">@copy('pages.organizations.show.select-a-worker')</option>
            @foreach ($workers as $worker)
                <option value="{{ $worker->id }}">{{ $worker->name }}@if ($worker->server_label) — {{ $worker->server_label }}@endif</option>
            @endforeach
        </select>
        <button type="submit">@copy('pages.organizations.show.assign-worker')</button>
    </form>
    @endif

@endsection
