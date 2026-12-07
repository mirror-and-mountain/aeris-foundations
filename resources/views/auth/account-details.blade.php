<form class="card" method="post" action="{{ $profileRoute }}">
    @csrf @method('PUT')
    <h2>@copy('pages.auth.account-details.account-details')</h2>
    <label for="account-name">@copy('pages.auth.account-details.name')</label>
    <input id="account-name" name="name" value="{{ old('name', $user->name) }}" maxlength="255" autocomplete="name" required>
    <label for="account-email">@copy('pages.auth.account-details.email-address')</label>
    <input id="account-email" name="email" type="email" value="{{ old('email', $user->email) }}" maxlength="255" autocomplete="email" required>
    <small>@copy('pages.auth.account-details.changing-your-email-changes-the-address-you')</small>
    @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'update', 'record' => $user])
    <button class="button" type="submit">@copy('pages.auth.account-details.save-account-details')</button>
</form>
