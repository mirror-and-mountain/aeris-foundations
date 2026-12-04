@extends('aeris::sites.layout')

@section('title', $organization->name)

@section('content')
    @php($canManageInfrastructure = auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
    <nav aria-label="@copy('organizations.show.breadcrumb')"><a href="{{ route('organizations.index') }}">@copy('organizations.show.organizations')</a> / <span aria-current="page">{{ $organization->name }}</span></nav>
    <h1>{{ $organization->name }}</h1>
    <nav class="section-nav" aria-label="@copy('organizations.show.organization-sections')">
        <a href="{{ route('organizations.show', $organization) }}" @if (request()->routeIs('organizations.show')) aria-current="page" @endif>@copy('organizations.show.overview')</a>
        @if ($usersEnabled)<a href="{{ route('organizations.people', $organization) }}" @if (request()->routeIs('organizations.people*')) aria-current="page" @endif>@copy('organizations.show.people')</a>@endif
        <a href="{{ route('organizations.domains', $organization) }}">@copy('organizations.show.domains')</a>
        @if ($canManageInfrastructure)<a href="{{ route('organizations.workers', $organization) }}" @if (request()->routeIs('organizations.workers')) aria-current="page" @endif>@copy('organizations.show.workers')</a>@endif
        <a href="{{ route('organizations.settings', $organization) }}" @if (request()->routeIs('organizations.settings')) aria-current="page" @endif>@copy('organizations.show.settings')</a>
    </nav>

    @if (request()->routeIs('organizations.show'))
    @if ($canManageInfrastructure)
    @foreach ($onboardingRequests as $onboarding)
        @if ($onboarding->state === 'pending')
            <section class="card">
                <h2>@copy('organizations.show.unconfirmed-onboarding-delivery')</h2>
                <p>@copy('organizations.show.request') {{ $onboarding->id }} @copy('organizations.show.may-still-be-sending-or-may-have')</p>
                <form method="post" action="{{ route('organizations.onboarding.review', [$organization, $onboarding->id]) }}">
                    @csrf
                    <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> @copy('organizations.show.i-inspected-delivery-and-confirmed-the-original')</label>
                    <label for="review-onboarding-{{ $onboarding->id }}">@copy('organizations.show.type') {{ $organization->slug }} @copy('organizations.show.to-record-the-review')</label>
                    <input id="review-onboarding-{{ $onboarding->id }}" name="confirmation" required>
                    <button type="submit">@copy('organizations.show.mark-delivery-reviewed')</button>
                </form>
            </section>
        @endif
    @endforeach
    @endif

    <div class="dashboard-grid">
        <section class="card dashboard-stat"><div><h2>@copy('organizations.show.sites')</h2><p>{{ $sites->count() }} {{ $sites->count() === 1 ? \MM\Aeris\Support\Copy::text('organizations.show.site') : \MM\Aeris\Support\Copy::text('organizations.show.sites-2') }}</p><a href="{{ route('organizations.sites.create', $organization) }}">@copy('organizations.show.create-a-site')</a></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-sites"></use></svg></section>
        @if ($usersEnabled)<section class="card dashboard-stat"><div><h2>@copy('organizations.show.people-2')</h2><p>{{ $members->total() }} {{ $members->total() === 1 ? \MM\Aeris\Support\Copy::text('organizations.show.member') : \MM\Aeris\Support\Copy::text('organizations.show.members') }}</p><a href="{{ route('organizations.people', $organization) }}">@copy('organizations.show.manage-people')</a></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-users"></use></svg></section>@endif
        <section class="card dashboard-stat"><div><h2>@copy('organizations.show.domains')</h2><p>{{ $domains->count() }} {{ $domains->count() === 1 ? \MM\Aeris\Support\Copy::text('organizations.show.domain') : \MM\Aeris\Support\Copy::text('organizations.show.domains-2') }}</p><a href="{{ route('organizations.domains', $organization) }}">@copy('organizations.show.manage-domains')</a></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></section>
    </div>
    <h2>@copy('organizations.show.sites-and-environments')</h2>
    @include('aeris::sites.organization-table', ['siteTableMode' => 'management'])
    @endif

    @if (request()->routeIs('organizations.settings'))
    <form class="card" method="post" action="{{ route('organizations.details.update', $organization) }}">
        @csrf @method('PUT')
        <h2>@copy('organizations.show.organization-details')</h2>
        <label for="name">@copy('organizations.show.name')</label>
        <input id="name" name="name" maxlength="255" value="{{ old('name', $organization->name) }}" required>
        <label for="slug">@copy('organizations.show.slug')</label>
        <input id="slug" name="slug" maxlength="63" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="{{ old('slug', $organization->slug) }}" required>
        @include('aeris::forms.fields', ['form' => 'organization', 'operation' => 'update', 'record' => $organization])
        <button class="button" type="submit">@copy('organizations.show.save-details')</button>
    </form>

    @if ($canManageInfrastructure)
    <form class="card" method="post" action="{{ route('organizations.limits.update', $organization) }}">
        @csrf @method('PUT')
        <h2>@copy('organizations.show.organization-limits') @include('aeris::guides.trigger', ['guide' => 'organizations.show.organization-limits', 'title' => \MM\Aeris\Support\Copy::text('organizations.show.organization-limits')])</h2>
        <label for="domain_limit">@copy('organizations.show.maximum-domain-claims')</label>
        <input id="domain_limit" name="domain_limit" type="number" min="0" max="100000" value="{{ old('domain_limit', $organization->domain_limit) }}">

        <label for="site_limit">@copy('organizations.show.maximum-organization-sites')</label>
        <input id="site_limit" name="site_limit" type="number" min="0" max="100000" value="{{ old('site_limit', $organization->site_limit) }}">

        <button class="button" type="submit">@copy('organizations.show.save-limit')</button>
    </form>
    @endif
    @if ($usersEnabled)
    <form class="card" method="post" action="{{ route('organizations.update', $organization) }}">
        @csrf @method('PUT')
        <h2>@copy('organizations.show.organization-security')</h2>
        <label for="require_mfa">@copy('organizations.show.require-two-factor-authentication-to-access-organization')</label>
        <select id="require_mfa" name="require_mfa">
            <option value="0" @selected(! $organization->require_mfa)>@copy('organizations.show.no')</option>
            <option value="1" @selected($organization->require_mfa)>@copy('organizations.show.yes')</option>
        </select>
        <button class="button" type="submit">@copy('organizations.show.save-security-settings')</button>
    </form>
    @endif
    <form class="card" method="post" action="{{ route('organizations.destroy', $organization) }}">
        @csrf @method('DELETE')
        <h2>@copy('organizations.show.delete-organization')</h2>
        <p>@copy('organizations.show.sites-domains-and-worker-assignments-must-be')</p>
        <label for="confirmation">@copy('organizations.show.type') {{ $organization->slug }} @copy('organizations.show.to-confirm')</label>
        <input id="confirmation" name="confirmation" required>
        <button class="button-danger" type="submit">@copy('organizations.show.delete-organization')</button>
    </form>
    @endif

    @if ($usersEnabled && request()->routeIs('organizations.people.add'))
    <h2>@copy('organizations.show.add-people')</h2>
    <p><a href="{{ route('organizations.people', $organization) }}">@copy('organizations.show.back-to-people')</a></p>
    @include('aeris::user.create-account-form', ['action' => route('organizations.members.create', $organization)])
    @if ($canManageInfrastructure)
    <details class="card" @if ($errors->has('user_email') || $errors->has('user_role')) open @endif>
        <summary>@copy('organizations.show.add-an-existing-user')</summary>
        <form method="post" action="{{ route('organizations.members.attach', $organization) }}">
            @csrf
            <h3>@copy('organizations.show.add-an-existing-user') @include('aeris::guides.trigger', ['guide' => 'organizations.show.add-an-existing-user', 'title' => \MM\Aeris\Support\Copy::text('organizations.show.add-an-existing-user')])</h3>

            <label for="existing-user-email">@copy('organizations.show.user-email')</label>
            <input id="existing-user-email" name="user_email" type="email" maxlength="255" value="{{ old('user_email') }}" required>
            <label for="existing-user-role">@copy('organizations.show.organization-role')</label>
            <select id="existing-user-role" name="user_role">
                @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
                    <option value="{{ $role->value }}" @selected(old('user_role', 'viewer') === $role->value)>{{ \MM\Aeris\Support\Copy::text('organizations.show.roles.'.$role->value) }}</option>
                @endforeach
            </select>
            <button type="submit">@copy('organizations.show.add-user')</button>
        </form>
    </details>
    @endif
    <form class="card" method="post" action="{{ route('organizations.invitations.send', $organization) }}">
        @csrf
        <h2>@copy('organizations.show.invite-a-user') @include('aeris::guides.trigger', ['guide' => 'organizations.show.invite-a-user', 'title' => \MM\Aeris\Support\Copy::text('organizations.show.invite-a-user')])</h2>

        <label for="email">@copy('organizations.show.email')</label>
        <input id="email" name="email" type="email" maxlength="255" required>
        <label for="role">@copy('organizations.show.role')</label>
        <select id="role" name="role">
            <option value="viewer">@copy('organizations.show.viewer')</option>
            <option value="member">@copy('organizations.show.member-2')</option>
            <option value="admin">@copy('organizations.show.admin')</option>
            <option value="owner">@copy('organizations.show.owner')</option>
        </select>
        <button class="button" type="submit">@copy('organizations.show.send-invitation')</button>
    </form>
    @endif

    @if ($usersEnabled && request()->routeIs('organizations.people'))
    <h2>@copy('organizations.show.users')</h2>
    <p><a class="button" href="{{ route('organizations.people.add', $organization) }}">@copy('organizations.show.add-people')</a></p>
    @include('aeris::user.member-filter')
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">@copy('organizations.show.name')</th><th scope="col">@copy('organizations.show.email')</th><th scope="col">@copy('organizations.show.role')</th><th scope="col">@copy('organizations.show.actions')</th></tr></thead>
        <tbody>
        @forelse ($members as $member)
            <tr><td>{{ $member->name }}</td><td>{{ $member->email }}</td><td>{{ \MM\Aeris\Support\Copy::text('organizations.show.roles.'.$member->pivot->role->value) }}</td><td>
            <details><summary>@copy('organizations.show.manage-membership')</summary>
            <p>@copy('organizations.show.removing-a-person-ends-their-access-to')</p>
            <form method="post" action="{{ route('organizations.members.update', [$organization, $member->id]) }}">
                @csrf @method('PUT')
                <label for="member-{{ $member->id }}">@copy('organizations.show.change-membership')</label>
                <select id="member-{{ $member->id }}" name="role">
                    @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
                        <option value="{{ $role->value }}" @selected($member->pivot->role === $role)>{{ \MM\Aeris\Support\Copy::text('organizations.show.roles.'.$role->value) }}</option>
                    @endforeach
                    <option value="remove">@copy('organizations.show.remove-member')</option>
                </select>
                <button class="button" type="submit">@copy('organizations.show.update-membership')</button>
            </form>
            </details>
            </td></tr>
        @empty
            <tr><td colspan="4">@copy('organizations.show.no-users-found')</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    @include('aeris::user.member-pagination')
    <h2>@copy('organizations.show.pending-invitations')</h2>
    <div class="card">
        @forelse ($invitations as $invitation)
            <p>{{ $invitation->email }} — {{ $invitation->role->value }} @copy('organizations.show.expires') {{ $invitation->expires_at->toDateTimeString() }})</p>
            <form method="post" action="{{ route('organizations.invitations.revoke', [$organization, $invitation]) }}">
                @csrf @method('DELETE')
                <button class="button" type="submit">@copy('organizations.show.revoke')</button>
            </form>
        @empty
            <p>@copy('organizations.show.no-pending-invitations')</p>
        @endforelse
    </div>
    @endif
    @if ($canManageInfrastructure && request()->routeIs('organizations.workers'))
    <h2>@copy('organizations.show.assigned-workers') @include('aeris::guides.trigger', ['guide' => 'organizations.show.assigned-workers', 'title' => \MM\Aeris\Support\Copy::text('organizations.show.assigned-workers')])</h2>

    <div class="card table-scroll">
        <table class="site-table">
            <thead><tr><th scope="col">@copy('organizations.show.worker')</th><th scope="col">@copy('organizations.show.server')</th><th scope="col">@copy('organizations.show.actions')</th></tr></thead>
            <tbody>
            @forelse ($workerAssignments as $assignment)
                <tr>
                    <td>
                        @if ($assignment->workerConnection)
                            <a class="site-name" href="{{ route('workers.show', $assignment->workerConnection) }}">{{ $assignment->workerConnection->name }}</a>
                        @else
                            @copy('organizations.show.missing-worker-connection') {{ $assignment->worker_connection_id }}
                        @endif
                    </td>
                    <td>{{ $assignment->workerConnection?->server_label ?? \MM\Aeris\Support\Copy::text('organizations.show.not-specified') }}</td>
                    <td x-data="{busy:false}">
                        @if (in_array($assignment->worker_connection_id, $workersInUse))
                            <button type="button" class="button-secondary" disabled aria-label="@copy('organizations.show.remove-worker-assignment')" aria-describedby="worker-in-use-{{ $assignment->id }}">×</button>
                            <span id="worker-in-use-{{ $assignment->id }}">@copy('organizations.show.worker-in-use')</span>
                        @else
                            <button type="button" class="button-secondary" aria-label="@copy('organizations.show.remove-worker-assignment')" x-on:click="$refs.removeWorker.showModal()">×</button>
                            <x-aeris::modal class="confirmation-dialog" x-ref="removeWorker" aria-labelledby="remove-worker-heading-{{ $assignment->id }}" x-on:cancel="if(busy) $event.preventDefault()">
                                <div class="policy-dialog-header">
                                    <h3 id="remove-worker-heading-{{ $assignment->id }}">@copy('organizations.show.remove-worker-assignment')</h3>
                                    <button type="button" class="policy-close" aria-label="@copy('common.notices.close')" x-on:click="$refs.removeWorker.close()" :disabled="busy">×</button>
                                </div>
                                <p>@copy('organizations.show.confirm-remove-worker-assignment') {{ $assignment->workerConnection?->name ?? $assignment->worker_connection_id }}?</p>
                                <form method="post" action="{{ route('organizations.workers.destroy', [$organization, $assignment->worker_connection_id]) }}" x-on:submit="if(busy) $event.preventDefault(); else busy = true">
                                    @csrf @method('DELETE')
                                    <input type="hidden" name="confirmation" value="1">
                                    <div class="policy-dialog-actions">
                                        <button type="button" class="button-secondary" x-on:click="$refs.removeWorker.close()" :disabled="busy" autofocus>@copy('common.notices.close')</button>
                                        <button type="submit" class="button-danger" :disabled="busy">@copy('organizations.show.remove-worker-assignment')</button>
                                    </div>
                                </form>
                            </x-aeris::modal>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="3">@copy('organizations.show.no-workers-assigned')</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <form class="card" method="post" action="{{ route('organizations.workers.store', $organization) }}">
        @csrf
        <label for="worker_connection_id">@copy('organizations.show.assign-a-saved-worker')</label>
        <select id="worker_connection_id" name="worker_connection_id" required>
            <option value="">@copy('organizations.show.select-a-worker')</option>
            @foreach ($workers as $worker)
                <option value="{{ $worker->id }}">{{ $worker->name }}@if ($worker->server_label) — {{ $worker->server_label }}@endif</option>
            @endforeach
        </select>
        <button type="submit">@copy('organizations.show.assign-worker')</button>
    </form>
    @endif

@endsection
