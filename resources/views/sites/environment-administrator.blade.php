@extends('aeris::sites.layout')
@section('title', $site->title.': add WordPress administrator')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <a href="{{ $recordUrl }}#environment-{{ $environment->id }}">{{ ucfirst($environment->name) }}</a> / <span aria-current="page">Add WordPress administrator</span></nav>
    <h1>Add a WordPress administrator</h1>
    <p>Create a new administrator for <strong>{{ $site->title }} / {{ ucfirst($environment->name) }}</strong>. They will have full control of this WordPress environment.</p>
    @if ($errors->any())<div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @php($ready = $environment->status === 'ready' && $environment->worker_claim_confirmed && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending && ! $syncActive)
    @if (! $ready)<p class="notice">Start this environment and wait for any pending operations or synchronization to finish first.</p>@endif
    <section class="card">
        <p>This creates a new account only in the selected environment. Existing accounts cannot be changed here. Share the password securely and ask the person to change it after signing in.</p>
        <form method="post" action="{{ route($routePrefix.'.wordpress-administrators.store', $routeParameters + ['environment' => $environment->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true" x-on:pageshow.window="if ($event.persisted) busy = false">
            @csrf
            <fieldset @disabled(! $ready)>
                <label for="username">WordPress username</label>
                <input id="username" name="username" value="{{ old('username') }}" maxlength="60" autocomplete="off" required>
                <label for="email">Email address</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" maxlength="254" autocomplete="off" required>
                <label for="password">Initial password</label>
                <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
                <small>Use at least 12 characters. The portal does not save this password or email it to the user.</small>
                <label for="password-confirmation">Confirm password</label>
                <input id="password-confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
                <button type="submit" :disabled="busy"><span x-show="! busy">Create administrator</span><span class="spinner" x-cloak x-show="busy" role="status">Creating administrator…</span></button>
            </fieldset>
        </form>
    </section>
    <p><a href="{{ $recordUrl }}#environment-{{ $environment->id }}">Cancel and return to {{ $site->title }}</a></p>
@endsection
