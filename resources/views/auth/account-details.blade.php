<form class="card" method="post" action="{{ $profileRoute }}">
    @csrf @method('PUT')
    <h2>@copy('auth.account-details.account-details')</h2>
    <label for="account-name">@copy('auth.account-details.name')</label>
    <input id="account-name" name="name" value="{{ old('name', $user->name) }}" maxlength="255" autocomplete="name" required>
    <label for="account-email">@copy('auth.account-details.email-address')</label>
    <input id="account-email" name="email" type="email" value="{{ old('email', $user->email) }}" maxlength="255" autocomplete="email" required>
    @if ($userAccount)
        <small>@copy('auth.account-details.changing-your-email-takes-effect-immediately-and')</small>
    @else
        <small>@copy('auth.account-details.changing-your-email-changes-the-address-you')</small>
    @endif
    @include('aeris::forms.fields', ['form' => $userAccount ? 'user' : 'portal_user', 'operation' => 'update', 'record' => $user])
    <button class="button" type="submit">@copy('auth.account-details.save-account-details')</button>
</form>
@if ($userAccount && $user->email_verified_at === null)
    <div class="card">
        <h2>@copy('auth.account-details.verify-email-address')</h2>
        <p>@copy('auth.account-details.verify-your-email-address-before-creating-an')</p>
        <form method="post" action="{{ route('user.verification.send') }}">
            @csrf
            <button class="button button-secondary" type="submit">@copy('auth.account-details.send-verification-email')</button>
        </form>
    </div>
@endif
