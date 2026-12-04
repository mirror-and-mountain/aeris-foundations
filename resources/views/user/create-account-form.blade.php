<form class="card" method="post" action="{{ $action }}">
    @csrf
    <h2>@copy('user.create-account-form.create-a-user-account')</h2>
    <p>@copy('user.create-account-form.no-email-is-sent-share-the-initial')</p>
    <label for="user-name">@copy('user.create-account-form.name')</label>
    <input id="user-name" name="name" maxlength="255" value="{{ old('name') }}" required>
    <label for="user-email">@copy('user.create-account-form.email')</label>
    <input id="user-email" name="email" type="email" maxlength="255" value="{{ old('email') }}" required>
    <label for="user-password">@copy('user.create-account-form.initial-password-12-characters-minimum-72-bytes')</label>
    <input id="user-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
    <label for="user-password-confirmation">@copy('user.create-account-form.confirm-initial-password')</label>
    <input id="user-password-confirmation" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
    <label for="user-role">@copy('user.create-account-form.role')</label>
    <select id="user-role" name="role">
        @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
            <option value="{{ $role->value }}" @selected(old('role', 'viewer') === $role->value)>{{ \MM\Aeris\Support\Copy::text('user.create-account-form.roles.'.$role->value) }}</option>
        @endforeach
    </select>
    @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'create', 'record' => null])
    <button class="button" type="submit">@copy('user.create-account-form.create-user')</button>
</form>
