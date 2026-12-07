@extends('aeris::layouts.app')
@section('title', $portalUser ? \MM\Aeris\Support\Copy::text('forms.users.portal-account.edit-portal-user') : \MM\Aeris\Support\Copy::text('forms.users.portal-account.create-a-portal-user'))
@section('content')
    <nav aria-label="@copy('forms.users.portal-account.breadcrumb')"><a href="{{ route('management.users.index') }}">@copy('forms.users.portal-account.portal-users')</a> / <span aria-current="page">{{ $portalUser ? $portalUser->name : \MM\Aeris\Support\Copy::text('forms.users.portal-account.create') }}</span></nav>
    <h1>{{ $portalUser ? \MM\Aeris\Support\Copy::text('forms.users.portal-account.edit-portal-user') : \MM\Aeris\Support\Copy::text('forms.users.portal-account.create-a-portal-user') }}</h1>
    <form class="card" method="post" action="{{ $portalUser ? route('management.users.update', $portalUser->id) : route('management.users.store') }}">
        @csrf
        @if ($portalUser) @method('PUT') @endif
        @unless ($portalUser)<p>@copy('forms.users.portal-account.no-invitation-is-sent-share-the-initial')</p>@endunless
        <label for="portal-name">@copy('forms.users.portal-account.name')</label>
        <input id="portal-name" name="name" maxlength="255" value="{{ old('name', $portalUser?->name) }}" required>
        <label for="portal-email">@copy('forms.users.portal-account.email')</label>
        <input id="portal-email" name="email" type="email" maxlength="255" value="{{ old('email', $portalUser?->email) }}" required>
        @unless ($portalUser)
            <label for="portal-password">@copy('forms.users.portal-account.initial-password')</label>
            <input id="portal-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required aria-describedby="portal-password-help">
            <small id="portal-password-help">@copy('forms.users.portal-account.use-at-least-12-characters-and-no')</small>
            <label for="portal-confirm">@copy('forms.users.portal-account.confirm-password')</label>
            <input id="portal-confirm" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        @endunless
        <div class="field-heading h-5">
            <label for="portal-role">@copy('forms.users.portal-account.role')</label>
            @include('aeris::guides.trigger', ['guide' => 'users.form.role', 'title' => \MM\Aeris\Support\Copy::text('forms.users.portal-account.role')])
        </div>
        <select id="portal-role" name="role">
            <option value="view_only" @selected(old('role', $portalUser?->role->value ?? 'view_only') === 'view_only') @disabled($portalUser?->id === auth('web')->id())>@copy('forms.users.portal-account.view-only')</option>
            <option value="organization_manager" @selected(old('role', $portalUser?->role->value) === 'organization_manager') @disabled($portalUser?->id === auth('web')->id())>@copy('forms.users.portal-account.organization-manager')</option>
            <option value="super_admin" @selected(old('role', $portalUser?->role->value) === 'super_admin')>@copy('forms.users.portal-account.super-admin')</option>
        </select>

        @if ($portalUser?->id === auth('web')->id()) <p class="muted">@copy('forms.users.portal-account.you-cannot-remove-your-own-super-admin')</p> @endif
        @include('aeris::forms.fields', ['form' => 'user', 'operation' => $portalUser ? 'update' : 'create', 'record' => $portalUser])
        <button class="button" type="submit">{{ $portalUser ? \MM\Aeris\Support\Copy::text('forms.users.portal-account.save-changes') : \MM\Aeris\Support\Copy::text('forms.users.portal-account.create-portal-user') }}</button>
    </form>
    @if ($portalUser)
        @include('aeris::alerts.preferences', ['alertUser' => $portalUser, 'alertAction' => route('management.users.alerts', $portalUser->id)])
    @endif
    @if ($portalUser?->role === \MM\Aeris\Enums\PortalRole::OrganizationManager)
        <section class="card">
            <h2>@copy('forms.users.portal-account.assigned-organizations')</h2>
            @forelse ($portalUser->organizationAssignments as $assignment)
                @php($assignedOrganization = $organizations->firstWhere('id', $assignment->organization_id))
                <form method="post" action="{{ route('management.users.unassign', [$portalUser->id, $assignment->id]) }}">
                    @csrf @method('DELETE')
                    {{ $assignedOrganization?->name ?? \MM\Aeris\Support\Copy::text('forms.users.portal-account.missing-organization').$assignment->organization_id }}
                    <button type="submit">@copy('forms.users.portal-account.remove-assignment')</button>
                </form>
            @empty
                <p>@copy('forms.users.portal-account.no-organizations-assigned-yet')</p>
            @endforelse
            <form method="post" action="{{ route('management.users.assign', $portalUser->id) }}">
                @csrf
                <label for="assign-organization">@copy('forms.users.portal-account.assign-an-organization')</label>
                <select id="assign-organization" name="organization_id" required>
                    <option value="">@copy('forms.users.portal-account.select-an-organization')</option>
                    @foreach ($organizations as $organization)<option value="{{ $organization->id }}">{{ $organization->name }}</option>@endforeach
                </select>
                <button type="submit">@copy('forms.users.portal-account.assign-organization')</button>
            </form>
        </section>
    @endif
    @if ($portalUser && $portalUser->id !== auth('web')->id())
        <p><a href="{{ route('management.users.delete', $portalUser->id) }}">@copy('forms.users.portal-account.delete-this-portal-user')</a></p>
    @endif
@endsection
