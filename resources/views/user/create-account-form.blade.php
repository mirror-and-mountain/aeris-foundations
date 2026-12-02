<form class="card" method="post" action="{{ $action }}">
    @csrf
    <h2>Create a user account</h2>
    <p>No email is sent. Share the initial password securely and ask the user to change it after signing in. They will still need to verify their email address.</p>
    <label for="user-name">Name</label>
    <input id="user-name" name="name" maxlength="255" value="{{ old('name') }}" required>
    <label for="user-email">Email</label>
    <input id="user-email" name="email" type="email" maxlength="255" value="{{ old('email') }}" required>
    <label for="user-password">Initial password (12 characters minimum, 72 bytes maximum)</label>
    <input id="user-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
    <label for="user-password-confirmation">Confirm initial password</label>
    <input id="user-password-confirmation" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
    <label for="user-role">Role</label>
    <select id="user-role" name="role">
        @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
            <option value="{{ $role->value }}" @selected(old('role', 'viewer') === $role->value)>{{ ucfirst($role->value) }}</option>
        @endforeach
    </select>
    @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'create', 'record' => null])
    <button class="button" type="submit">Create user</button>
</form>
