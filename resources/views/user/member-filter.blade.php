<form method="get" class="card directory-filters">
    <div>
    <label for="member-search">@copy('user.member-filter.search-users-by-name-or-email')</label>
    <input id="member-search" name="member_search" type="search" maxlength="100" value="{{ request('member_search') }}">
    </div><div>
    <label for="member-role">@copy('user.member-filter.filter-by-role')</label>
    <select id="member-role" name="member_role">
        <option value="">@copy('user.member-filter.all-roles')</option>
        @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
            <option value="{{ $role->value }}" @selected(request('member_role') === $role->value)>{{ \MM\Aeris\Support\Copy::text('user.member-filter.roles.'.$role->value) }}</option>
        @endforeach
    </select>
    </div>
    <button class="button" type="submit">@copy('user.member-filter.filter-users')</button>
</form>
