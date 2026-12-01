@extends('aeris::sites.layout')

@section('title', $organization->name)

@section('content')
    @php($canManageInfrastructure = auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
    <h1>{{ $organization->name }}</h1>
    <p><a href="{{ route('organizations.index') }}">All organizations</a></p>
    @if (session('status')) <p class="notice" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif

    @if ($canManageInfrastructure)
    @foreach ($onboardingRequests as $onboarding)
        @if ($onboarding->state === 'pending')
            <section class="card">
                <h2>Unconfirmed onboarding delivery</h2>
                <p>Request {{ $onboarding->id }} may still be sending or may have sent an invitation. Inspect mail delivery and the invitation below before taking action. Automatic retries do not resend it.</p>
                <form method="post" action="{{ route('organizations.onboarding.review', [$organization, $onboarding->id]) }}">
                    @csrf
                    <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> I inspected delivery and confirmed the original request is no longer running.</label>
                    <label for="review-onboarding-{{ $onboarding->id }}">Type {{ $organization->slug }} to record the review</label>
                    <input id="review-onboarding-{{ $onboarding->id }}" name="confirmation" required>
                    <button type="submit">Mark delivery reviewed</button>
                </form>
            </section>
        @endif
    @endforeach
    @endif

    <h2>Sites and environments</h2>
    @if (in_array(auth('management')->user()->role, [\MM\Aeris\Enums\PortalRole::SuperAdmin, \MM\Aeris\Enums\PortalRole::OrganizationManager], true))
        <p><a class="button" href="{{ route('organizations.sites.create', $organization) }}">Create a site</a></p>
    @endif
    <p><a href="{{ route('organizations.domains', $organization) }}">Manage and verify domains</a></p>
    @include('aeris::sites.organization-table', ['siteTableMode' => 'management'])

    <form class="card" method="post" action="{{ route('organizations.details.update', $organization) }}">
        @csrf @method('PUT')
        <h2>Organization details</h2>
        <label for="name">Name</label>
        <input id="name" name="name" maxlength="255" value="{{ old('name', $organization->name) }}" required>
        <label for="slug">Slug</label>
        <input id="slug" name="slug" maxlength="63" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="{{ old('slug', $organization->slug) }}" required>
        @include('aeris::forms.fields', ['form' => 'organization', 'operation' => 'update', 'record' => $organization])
        <button class="button" type="submit">Save details</button>
    </form>

    @if ($canManageInfrastructure)
    <form class="card" method="post" action="{{ route('organizations.limits.update', $organization) }}">
        @csrf @method('PUT')
        <h2>Organization limits</h2>
        <label for="domain_limit">Maximum domain claims</label>
        <input id="domain_limit" name="domain_limit" type="number" min="0" max="100000" value="{{ old('domain_limit', $organization->domain_limit) }}">
        <small>Leave blank for unlimited. Pending and verified claims count; reducing this limit does not remove existing claims. This is not a site limit.</small>
        <label for="site_limit">Maximum organization sites</label>
        <input id="site_limit" name="site_limit" type="number" min="0" max="100000" value="{{ old('site_limit', $organization->site_limit) }}">
        <small>Leave blank for unlimited. All site records, including unconfirmed reservations, count. Reducing the limit does not remove existing sites.</small>
        <button class="button" type="submit">Save limit</button>
    </form>
    @endif

    @if ($usersEnabled)
    @include('aeris::user.create-account-form', ['action' => route('organizations.members.create', $organization)])
    @if ($canManageInfrastructure)
    <details class="card" @if ($errors->has('user_email') || $errors->has('user_role')) open @endif>
        <summary>Add an existing user</summary>
        <form method="post" action="{{ route('organizations.members.attach', $organization) }}">
            @csrf
            <p>Add an existing account directly by email. No invitation or notification is sent; existing memberships are not changed.</p>
            <label for="existing-user-email">User email</label>
            <input id="existing-user-email" name="user_email" type="email" maxlength="255" value="{{ old('user_email') }}" required>
            <label for="existing-user-role">Organization role</label>
            <select id="existing-user-role" name="user_role">
                @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
                    <option value="{{ $role->value }}" @selected(old('user_role', 'viewer') === $role->value)>{{ ucfirst($role->value) }}</option>
                @endforeach
            </select>
            <button type="submit">Add user</button>
        </form>
    </details>
    @endif
    <form class="card" method="post" action="{{ route('organizations.update', $organization) }}">
        @csrf @method('PUT')
        <h2>Organization security</h2>
        <label for="require_mfa">Require MFA to access organization sites</label>
        <select id="require_mfa" name="require_mfa">
            <option value="0" @selected(! $organization->require_mfa)>No</option>
            <option value="1" @selected($organization->require_mfa)>Yes</option>
        </select>
        <button class="button" type="submit">Save policy</button>
    </form>

    <form class="card" method="post" action="{{ route('organizations.invitations.send', $organization) }}">
        @csrf
        <h2>Invite a user</h2>
        <p>Invitations expire after 48 hours and require a configured mail delivery service.</p>
        <label for="email">Email</label>
        <input id="email" name="email" type="email" maxlength="255" required>
        <label for="role">Role</label>
        <select id="role" name="role">
            <option value="viewer">Viewer</option>
            <option value="member">Member</option>
            <option value="admin">Admin</option>
            <option value="owner">Owner</option>
        </select>
        <button class="button" type="submit">Send invitation</button>
    </form>

    <h2>Users</h2>
    @include('aeris::user.member-filter')
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Actions</th></tr></thead>
        <tbody>
        @forelse ($members as $member)
            <tr><td>{{ $member->name }}</td><td>{{ $member->email }}</td><td>{{ ucfirst($member->pivot->role->value) }}</td><td>
            <details><summary>Manage membership</summary>
            <form method="post" action="{{ route('organizations.members.update', [$organization, $member->id]) }}">
                @csrf @method('PUT')
                <label for="member-{{ $member->id }}">Change membership</label>
                <select id="member-{{ $member->id }}" name="role">
                    @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
                        <option value="{{ $role->value }}" @selected($member->pivot->role === $role)>{{ ucfirst($role->value) }}</option>
                    @endforeach
                    <option value="remove">Remove member</option>
                </select>
                <button class="button" type="submit">Update membership</button>
            </form>
            </details>
            </td></tr>
        @empty
            <tr><td colspan="4">No users found.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    @include('aeris::user.member-pagination')
    <h2>Pending invitations</h2>
    <div class="card">
        @forelse ($invitations as $invitation)
            <p>{{ $invitation->email }} — {{ $invitation->role->value }} (expires {{ $invitation->expires_at->toDateTimeString() }})</p>
            <form method="post" action="{{ route('organizations.invitations.revoke', [$organization, $invitation]) }}">
                @csrf @method('DELETE')
                <button class="button" type="submit">Revoke</button>
            </form>
        @empty
            <p>No pending invitations.</p>
        @endforelse
    </div>
    @endif
    @if ($canManageInfrastructure)
    <h2>Assigned workers</h2>
    <p>Assign workers available for this organization's sites. Portal operators choose a worker when creating a site; all its environments stay on that worker.</p>
    @forelse ($workerAssignments as $assignment)
        <div class="card">
            <p>{{ $assignment->workerConnection?->name ?? 'Missing worker connection '.$assignment->worker_connection_id }}
                @if ($assignment->workerConnection?->server_label) · {{ $assignment->workerConnection->server_label }} @endif</p>
            <form method="post" action="{{ route('organizations.workers.destroy', [$organization, $assignment->worker_connection_id]) }}">
                @csrf @method('DELETE')
                <button type="submit">Remove worker assignment</button>
            </form>
        </div>
    @empty
        <p>No workers assigned.</p>
    @endforelse
    <form class="card" method="post" action="{{ route('organizations.workers.store', $organization) }}">
        @csrf
        <label for="worker_connection_id">Assign a saved worker</label>
        <select id="worker_connection_id" name="worker_connection_id" required>
            <option value="">Select a worker</option>
            @foreach ($workers as $worker)
                <option value="{{ $worker->id }}">{{ $worker->name }}@if ($worker->server_label) — {{ $worker->server_label }}@endif</option>
            @endforeach
        </select>
        <button type="submit">Assign worker</button>
    </form>
    @endif

    <h2>Organization domains</h2>
    <p>Cloudflare for SaaS is optional. Creating a hostname does not configure user DNS, a certificate or origin routing.</p>
    @forelse ($domains as $domain)
        <article class="card">
            <h3>{{ $domain->hostname }}</h3>
            <p>Ownership: {{ $domain->verified_at ? 'verified at '.$domain->verified_at->toDateTimeString() : 'unverified' }}</p>
            @if ($domain->cloudflareHostname)
                <p>Cloudflare reservation: {{ $domain->cloudflareHostname->state }}</p>
                <p>Zone: {{ $domain->cloudflareHostname->zone_id }} · Request ID: {{ $domain->cloudflareHostname->request_key }}</p>
                @if ($domain->cloudflareHostname->remote_id)
                    <p>Cloudflare hostname ID: {{ $domain->cloudflareHostname->remote_id }}</p>
                @endif
                @if ($canManageInfrastructure && $domain->cloudflareHostname->state === 'recorded' && $domain->cloudflareHostname->remote_id)
                    <form method="post" action="{{ route('organizations.domains.cloudflare.check', [$organization, $domain->id]) }}">
                        @csrf
                        <button type="submit">Check Cloudflare status</button>
                    </form>
                @endif
                @if ($canManageInfrastructure && config('aeris.cloudflare_provisioning_enabled') && $domain->cloudflareHostname->state === 'recorded')
                    <form method="post" action="{{ route('organizations.domains.cloudflare.destroy', [$organization, $domain->id]) }}">
                        @csrf @method('DELETE')
                        <p>This permanently deletes the hostname and revokes certificates issued for it.</p>
                        <label for="delete-cf-{{ $domain->id }}">Type {{ $domain->hostname }} to delete the Cloudflare hostname</label>
                        <input id="delete-cf-{{ $domain->id }}" name="confirmation" required>
                        <button type="submit">Delete Cloudflare hostname</button>
                    </form>
                @endif
                @if ($canManageInfrastructure)
                <form method="post" action="{{ route('organizations.domains.cloudflare.release', [$organization, $domain->id]) }}">
                    @csrf
                    <p>Release only after inspecting Cloudflare and confirming no request is still running. This does not delete or change Cloudflare resources or DNS.</p>
                    <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> I inspected Cloudflare and accept responsibility for any remaining resource.</label>
                    <label for="release-cf-{{ $domain->id }}">Type {{ $domain->hostname }} to release the reservation</label>
                    <input id="release-cf-{{ $domain->id }}" name="confirmation" required>
                    <button type="submit">Release reservation only</button>
                </form>
                @endif
            @elseif ($canManageInfrastructure && $domain->verified_at && config('aeris.cloudflare_provisioning_enabled'))
                <form method="post" action="{{ route('organizations.domains.cloudflare.store', [$organization, $domain->id]) }}">
                    @csrf
                    <button class="button" type="submit">Request Cloudflare hostname</button>
                </form>
            @endif
            @if (! $domain->cloudflareHostname)
                <form method="post" action="{{ route('organizations.domains.destroy', [$organization, $domain->id]) }}">
                    @csrf @method('DELETE')
                    <p>Removing this claim does not change DNS or any externally managed resource.</p>
                    <label for="remove-domain-{{ $domain->id }}">Type {{ $domain->hostname }} to remove the claim</label>
                    <input id="remove-domain-{{ $domain->id }}" name="confirmation" required>
                    <button type="submit">Remove domain claim</button>
                </form>
            @endif
        </article>
    @empty
        <p>No domains added.</p>
    @endforelse
    <form class="card" method="post" action="{{ route('organizations.destroy', $organization) }}">
        @csrf @method('DELETE')
        <h2>Delete organization</h2>
        <p>Sites, domain claims and worker assignments must be removed or transferred first. Memberships and invitations will be removed; user accounts remain.</p>
        <label for="confirmation">Type {{ $organization->slug }} to confirm</label>
        <input id="confirmation" name="confirmation" required>
        <button class="button-danger" type="submit">Delete organization</button>
    </form>
@endsection
