@extends('aeris::layouts.app')
@section('title', $customer->name)
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.customers.breadcrumb')">
        <a href="{{ route('management.customers.index') }}">@copy('pages.customers.title')</a> / <span aria-current="page">{{ $customer->name }}</span>
    </nav>
    <h1>@copy('pages.customers.edit-title')</h1>
    <form class="card customer-account-card" method="post" action="{{ route('management.customers.update', $customer->id) }}">
        @csrf @method('PUT')
        <label for="customer-name">@copy('pages.customers.name')</label>
        <input id="customer-name" name="name" maxlength="80" value="{{ old('name', $customer->name) }}" required>
        <label for="customer-email">@copy('pages.customers.email')</label>
        <input id="customer-email" name="email" type="email" maxlength="254" value="{{ old('email', $customer->email) }}" required>
        @if ($customer->email_verified_at)
            <p class="muted">@copy('pages.customers.email-verified-on', ['date' => $customer->email_verified_at->toDayDateTimeString()])</p>
        @else
            <p class="muted">@copy('pages.customers.email-not-verified')</p>
        @endif
        <button type="submit">@copy('pages.customers.save-account')</button>
    </form>

    <section class="card customer-account-card">
        <h2>@copy('pages.customers.password-reset')</h2>
        <p>@copy('pages.customers.password-reset-help')</p>
        <form method="post" action="{{ route('management.customers.reset-link', $customer->id) }}">
            @csrf
            <button type="submit">@copy('pages.customers.send-reset-link')</button>
        </form>
    </section>

    <section class="card">
        <h2>@copy('pages.customers.organizations')</h2>
        <div class="table-scroll">
            <table class="data-table customer-membership-table">
                <thead>
                    <tr>
                        <th scope="col">@copy('pages.customers.organization')</th>
                        <th scope="col">@copy('pages.customer-portals.role')</th>
                        <th scope="col">@copy('pages.customers.assigned-sites')</th>
                        <th scope="col">@copy('pages.customers.actions')</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($customer->memberships as $membership)
                        <tr x-data="{ role: @js(old('role', $membership->role)) }">
                            <td>
                                {{ $membership->organization?->name ?? $membership->organization_id }}
                                @if ($membership->role === 'owner' && ($ownerCounts[$membership->organization_id] ?? 0) <= 1)
                                    <span class="site-meta">@copy('pages.customers.last-owner-protection')</span>
                                @endif
                            </td>
                            <td>
                                <label class="sr-only" for="role-{{ $membership->id }}">@copy('pages.customer-portals.role')</label>
                                <select id="role-{{ $membership->id }}" name="role" form="membership-{{ $membership->id }}" x-model="role">
                                    <option value="owner">@copy('pages.customer-portals.owner')</option>
                                    <option value="reader">@copy('pages.customer-portals.reader')</option>
                                    <option value="site_admin">@copy('pages.customer-portals.site-administrator')</option>
                                </select>
                            </td>
                            <td>
                                <span x-show="role !== 'site_admin'">&mdash;</span>
                                <fieldset x-show="role === 'site_admin'" :disabled="role !== 'site_admin'">
                                    <legend class="sr-only">@copy('pages.customer-portals.site-assignments')</legend>
                                    @forelse (($membership->organization?->sites ?? collect()) as $site)
                                        <label class="checkbox-label">
                                            <input type="checkbox" name="site_ids[]" value="{{ $site->id }}"
                                                form="membership-{{ $membership->id }}"
                                                @checked($membership->sites->contains('id', $site->id))>
                                            {{ $site->title }}
                                        </label>
                                    @empty
                                        @copy('pages.customers.no-sites')
                                    @endforelse
                                </fieldset>
                            </td>
                            <td>
                                <div class="action-bar">
                                    <form id="membership-{{ $membership->id }}" method="post"
                                        action="{{ route('management.customers.memberships.update', [$customer->id, $membership->id]) }}">
                                        @csrf @method('PATCH')
                                        <button type="submit">@copy('pages.customers.save-membership')</button>
                                    </form>
                                    @unless ($membership->role === 'owner' && ($ownerCounts[$membership->organization_id] ?? 0) <= 1)
                                        <form method="post"
                                            action="{{ route('management.customers.memberships.destroy', [$customer->id, $membership->id]) }}">
                                            @csrf @method('DELETE')
                                            <x-aeris::icon-action type="submit" icon="delete" :danger="true"
                                                :label="\MM\Aeris\Support\Copy::text('pages.customers.remove-from-organization', ['organization' => $membership->organization?->name ?? $membership->organization_id])" />
                                        </form>
                                    @endunless
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4">@copy('pages.customers.no-organizations')</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @php($availableOrganizations = $organizations->whereNotIn('id', $customer->memberships->pluck('organization_id')->all()))
    @if ($availableOrganizations->isNotEmpty())
        <form class="card" method="post" action="{{ route('management.customers.memberships.store', $customer->id) }}"
            x-data="{ organization: '', role: 'reader' }">
            @csrf
            <h2>@copy('pages.customers.add-to-organization')</h2>
            <label for="membership-organization">@copy('pages.customers.organization')</label>
            <select id="membership-organization" name="organization_id" x-model="organization" required>
                <option value="">@copy('pages.customers.select-organization')</option>
                @foreach ($availableOrganizations as $candidate)
                    <option value="{{ $candidate->id }}">{{ $candidate->name }}</option>
                @endforeach
            </select>
            <label for="new-membership-role">@copy('pages.customer-portals.role')</label>
            <select id="new-membership-role" name="role" x-model="role">
                <option value="owner">@copy('pages.customer-portals.owner')</option>
                <option value="reader">@copy('pages.customer-portals.reader')</option>
                <option value="site_admin">@copy('pages.customer-portals.site-administrator')</option>
            </select>
            @foreach ($availableOrganizations as $candidate)
                <fieldset x-show="organization === @js($candidate->id)" :disabled="organization !== @js($candidate->id) || role !== 'site_admin'">
                    <legend>@copy('pages.customers.site-assignments-for', ['organization' => $candidate->name])</legend>
                    @foreach ($candidate->sites as $site)
                        <label class="checkbox-label">
                            <input type="checkbox" name="site_ids[]" value="{{ $site->id }}">
                            {{ $site->title }}
                        </label>
                    @endforeach
                </fieldset>
            @endforeach
            <button type="submit">@copy('pages.customers.add-membership')</button>
        </form>
    @endif

    <section class="card">
        <h2>@copy('pages.customers.delete-account')</h2>
        <p>@copy('pages.customers.delete-account-help')</p>
        <p><a class="button danger" href="{{ route('management.customers.delete', $customer->id) }}">@copy('pages.customers.delete-account')</a></p>
    </section>
@endsection
