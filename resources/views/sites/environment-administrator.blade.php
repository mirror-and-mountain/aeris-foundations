@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('sites.environment-administrator.title', ['site' => $site->title]))
@section('content')
    <nav aria-label="@copy('sites.environment-administrator.breadcrumb')"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <a href="{{ $recordUrl }}#environment-{{ $environment->id }}">{{ config('aeris-copy.sites.environment-administrator.environment-names.'.$environment->name, ucfirst($environment->name)) }}</a> / <span aria-current="page">@copy('sites.environment-administrator.add-wordpress-administrator-2')</span></nav>
    <h1>@copy('sites.environment-administrator.add-a-wordpress-administrator') @include('aeris::guides.trigger', ['guide' => 'sites.environment-administrator.account', 'title' => \MM\Aeris\Support\Copy::text('sites.environment-administrator.guide.account.heading')])</h1>

    @php($ready = $environment->status === 'ready' && $environment->worker_claim_confirmed && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending && ! $syncActive)
    @if (! $ready)<p class="notice">@copy('sites.environment-administrator.start-this-environment-and-wait-for-any-pending-operations-or-synchroniz')</p>@endif
    <section class="card">
        <p class="notice">@copy('sites.environment-administrator.the-new-account-will-have-full-control-of-this-wordpress-environment')</p>

        <form method="post" action="{{ route($routePrefix.'.wordpress-administrators.store', $routeParameters + ['environment' => $environment->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true" x-on:pageshow.window="if ($event.persisted) busy = false">
            @csrf
            <fieldset @disabled(! $ready)>
                <label for="username">@copy('sites.environment-administrator.wordpress-username')</label>
                <input id="username" name="username" value="{{ old('username') }}" maxlength="60" autocomplete="off" required>
                <label for="email">@copy('sites.environment-administrator.email-address')</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" maxlength="254" autocomplete="off" required>
                <label for="password">@copy('sites.environment-administrator.initial-password')</label>
                <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>

                <label for="password-confirmation">@copy('sites.environment-administrator.confirm-password')</label>
                <input id="password-confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
                <button type="submit" :disabled="busy"><span x-show="! busy">@copy('sites.environment-administrator.create-administrator')</span><span class="spinner" x-cloak x-show="busy" role="status">@copy('sites.environment-administrator.creating-administrator')</span></button>
            </fieldset>
        </form>
    </section>
    <p><a href="{{ $recordUrl }}#environment-{{ $environment->id }}">@copy('sites.environment-administrator.cancel-and-return-to-value', ['value' => $site->title])</a></p>
@endsection
