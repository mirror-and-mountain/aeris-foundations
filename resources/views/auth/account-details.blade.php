<form class="card" method="post" action="{{ $profileRoute }}">
    @csrf @method('PUT')
    <h2>Account details</h2>
    <label for="account-name">Name</label>
    <input id="account-name" name="name" value="{{ old('name', $user->name) }}" maxlength="255" autocomplete="name" required>
    <label for="account-email">Email address</label>
    <input id="account-email" name="email" type="email" value="{{ old('email', $user->email) }}" maxlength="255" autocomplete="email" required>
    @if ($userAccount)
        <small>Changing your email takes effect immediately and requires verification of the new address.</small>
    @else
        <small>Changing your email changes the address you use to sign in.</small>
    @endif
    @include('aeris::forms.fields', ['form' => $userAccount ? 'user' : 'portal_user', 'operation' => 'update', 'record' => $user])
    <button class="button" type="submit">Save account details</button>
</form>
@if ($userAccount && $user->email_verified_at === null)
    <div class="card">
        <h2>Verify email address</h2>
        <p>Verify your email address before creating an organization or accepting an invitation for an existing account.</p>
        <form method="post" action="{{ route('user.verification.send') }}">
            @csrf
            <button class="button button-secondary" type="submit">Send verification email</button>
        </form>
    </div>
@endif
