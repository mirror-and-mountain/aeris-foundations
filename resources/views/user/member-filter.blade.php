<form method="get" class="card directory-filters">
    <div>
    <label for="member-search">Search users by name or email</label>
    <input id="member-search" name="member_search" type="search" maxlength="100" value="{{ request('member_search') }}">
    </div><div>
    <label for="member-role">Filter by role</label>
    <select id="member-role" name="member_role">
        <option value="">All roles</option>
        @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
            <option value="{{ $role->value }}" @selected(request('member_role') === $role->value)>{{ ucfirst($role->value) }}</option>
        @endforeach
    </select>
    </div>
    <button class="button" type="submit">Filter users</button>
</form>
