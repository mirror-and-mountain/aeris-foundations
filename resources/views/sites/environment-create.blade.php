@extends('aeris::sites.layout')
@section('title', $site->title.': create environment')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <span aria-current="page">Create environment</span></nav>
    <h1>Create an environment</h1>
    <p>Site: <a href="{{ $recordUrl }}">{{ $site->title }}</a>. New environments use the development environment's worker.</p>
    @if ($errors->any())<div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @php($root = $site->developmentEnvironment)
    @php($ready = $root && $root->status === 'ready' && $root->worker_claim_confirmed && ! $root->worker_action_pending && ! $root->worker_deletion_pending)
    @if (! $ready)<p class="notice error">Start development and resolve pending worker operations before creating an environment.</p>@endif
    <section class="card">
        <p>The existing theme is copied without Git metadata or secrets. WordPress data and uploads start fresh; no synchronization runs during provisioning.</p>
        <form method="post" action="{{ route($routePrefix.'.store', $routeParameters) }}">
            @csrf
            <fieldset @disabled(! $ready)>
                <label>Environment<select name="name">@foreach (['staging', 'production'] as $name)@if (! $site->environments->contains('name', $name))<option value="{{ $name }}" @selected(old('name') === $name)>{{ ucfirst($name) }}</option>@endif @endforeach</select></label>
                <label>HTTPS origin (optional with automatic vanity domains)<input name="public_url" type="url" value="{{ old('public_url') }}"></label>
                <small>Organization sites require a verified domain or automatic vanity domain. Local sites may use a worker-selected loopback port.</small>
                <label>WordPress administrator username<input name="admin_user" maxlength="60" value="{{ old('admin_user', 'admin') }}" required></label>
                <label>Administrator email<input name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" required></label>
                <label>Administrator password<input name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required></label>
                <label>Confirm password<input name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required></label>
                <button>Provision fresh environment</button>
            </fieldset>
        </form>
    </section>
    <p><a href="{{ $recordUrl }}">Cancel and return to {{ $site->title }}</a></p>
@endsection
