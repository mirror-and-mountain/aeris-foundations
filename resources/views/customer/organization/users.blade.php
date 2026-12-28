<h2>@copy('pages.customer-portals.members')</h2>
@php($analyticsConfigured = app(\MM\Aeris\Integrations\Umami\Services\Umami::class)->configured())
<div class="card table-scroll"><table class="data-table">
    <thead><tr><th scope="col">@copy('pages.customer-portals.operator-user')</th><th scope="col">@copy('pages.customer-portals.email')</th><th scope="col">@copy('pages.customer-portals.role')</th><th scope="col">@copy('pages.customer-portals.actions')</th></tr></thead>
    <tbody>
        @foreach ($members as $member)
            @php($isSelf = (int) $member->portal_user_id === (int) auth('customer')->id())
            <tr>
                <td><a href="{{ route('customer.members.show', [$organization->id, $member->id]) }}">{{ $member->user->name }}</a></td><td>{{ $member->user->email }}</td>
                <td>
                    @if ($isSelf)
                        @copy('pages.customer-portals.owner')
                    @else
                        <form id="member-{{ $member->id }}" method="post" action="{{ route('customer.members.update', [$organization->id, $member->id]) }}" x-data="{ role: @js($member->role) }">
                            @csrf @method('PATCH')
                            <label for="role-{{ $member->id }}">@copy('pages.customer-portals.role')</label>
                            <select id="role-{{ $member->id }}" name="role" x-model="role"><option value="owner">@copy('pages.customer-portals.owner')</option><option value="reader">@copy('pages.customer-portals.reader')</option><option value="site_admin">@copy('pages.customer-portals.site-administrator')</option></select>
                            <fieldset :disabled="role !== 'site_admin'"><legend>@copy('pages.customer-portals.site-assignments')</legend>
                                @foreach ($sites as $site)<label class="checkbox-label"><input type="checkbox" name="site_ids[]" value="{{ $site->id }}" @checked($member->sites->contains('id', $site->id))> {{ $site->title }}</label>@endforeach
                            </fieldset>
                            @if ($analyticsConfigured)
                                <label for="analytics-access-{{ $member->id }}">@copy('pages.customer-portals.analytics-access')</label>
                                <select id="analytics-access-{{ $member->id }}" name="analytics_access">
                                    <option value="" @selected($member->analytics_access === null)>@copy('pages.customer-portals.analytics-access-default')</option>
                                    @foreach (\MM\Aeris\Analytics\Services\AnalyticsAccess::LEVELS as $level)
                                        <option value="{{ $level }}" @selected($member->analytics_access === $level)>@copy('pages.customer-portals.analytics-access-levels.'.$level)</option>
                                    @endforeach
                                </select>
                            @endif
                        </form>
                    @endif
                </td>
                <td><div class="action-bar">
                    @unless ($isSelf)
                        <button class="icon-action" type="submit" form="member-{{ $member->id }}" title="Save {{ $member->user->name }}" aria-label="Save {{ $member->user->name }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></button>
                    @endunless
                    @unless ($isSelf || ($member->role === 'owner' && $ownerCount <= 1))
                        <form method="post" action="{{ route('customer.members.destroy', [$organization->id, $member->id]) }}">@csrf @method('DELETE')<button class="icon-action danger" type="submit" title="Remove {{ $member->user->name }}" aria-label="Remove {{ $member->user->name }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></button></form>
                    @endunless
                </div></td>
            </tr>
        @endforeach
    </tbody>
</table></div>
<form class="card" method="post" action="{{ route('customer.invitations.store', $organization->id) }}" x-data="{ role: @js(old('role', 'reader')) }">
    @csrf
    <h2>@copy('pages.customer-portals.invite-customer')</h2>
    <label for="invite-email">@copy('pages.customer-portals.email')</label><input id="invite-email" name="email" type="email" maxlength="254" value="{{ old('email') }}" required>
    <label for="invite-role">@copy('pages.customer-portals.role')</label><select id="invite-role" name="role" x-model="role"><option value="reader">@copy('pages.customer-portals.reader')</option><option value="owner">@copy('pages.customer-portals.owner')</option><option value="site_admin">@copy('pages.customer-portals.site-administrator')</option></select>
    <fieldset :disabled="role !== 'site_admin'"><legend>@copy('pages.customer-portals.site-assignments')</legend>
        @foreach ($sites as $site)<label class="checkbox-label"><input type="checkbox" name="site_ids[]" value="{{ $site->id }}" @checked(is_array(old('site_ids')) && in_array($site->id, old('site_ids')))> {{ $site->title }}</label>@endforeach
    </fieldset>
    <button type="submit">@copy('pages.customer-portals.send-invitation')</button>
</form>
