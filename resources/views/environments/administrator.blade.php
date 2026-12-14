@extends($layout ?? 'aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.sites.environments.administrator.title', ['site' => $site->title]))
@section('content')
    <nav aria-label="@copy('pages.sites.environments.administrator.breadcrumb')"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <a href="{{ $recordUrl }}#environment-{{ $environment->id }}">{{ config('aeris-copy.pages.sites.environments.administrator.environment-names.'.$environment->name, ucfirst($environment->name)) }}</a> / <span aria-current="page">@copy('pages.sites.environments.administrator.add-wordpress-administrator-2')</span></nav>
    <h1>@copy('pages.sites.environments.administrator.add-a-wordpress-administrator') @include('aeris::guides.trigger', ['guide' => 'environments.administrator.account', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.administrator.account.heading')])</h1>

    @php($ready = $environment->status === 'ready' && $environment->worker_claim_confirmed && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending && ! $syncActive)
    @if (! $ready)<p class="notice">@copy('pages.sites.environments.administrator.start-this-environment-and-wait-for-any-pending-operations-or-synchroniz')</p>@endif
    <section class="card">
        <p class="notice">@copy('pages.sites.environments.administrator.the-new-account-will-have-full-control-of-this-wordpress-environment')</p>

        <form method="post" action="{{ route($routePrefix.'.wordpress-administrators.store', $routeParameters + ['environment' => $environment->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true" x-on:pageshow.window="if ($event.persisted) busy = false">
            @csrf
            <fieldset @disabled(! $ready)>
                <label for="username">@copy('pages.sites.environments.administrator.wordpress-username')</label>
                <input id="username" name="username" value="{{ old('username') }}" maxlength="60" autocomplete="off" required>
                <label for="email">@copy('pages.sites.environments.administrator.email-address')</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" maxlength="254" autocomplete="off" required>
                <label for="password">@copy('pages.sites.environments.administrator.initial-password')</label>
                <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>

                <label for="password-confirmation">@copy('pages.sites.environments.administrator.confirm-password')</label>
                <input id="password-confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
                <button type="submit" :disabled="busy"><span x-show="! busy">@copy('pages.sites.environments.administrator.create-administrator')</span><span class="spinner" x-cloak x-show="busy" role="status">@copy('pages.sites.environments.administrator.creating-administrator')</span></button>
            </fieldset>
        </form>
    </section>
    <p><a href="{{ $recordUrl }}#environment-{{ $environment->id }}">@copy('pages.sites.environments.administrator.cancel-and-return-to-value', ['value' => $site->title])</a></p>
@endsection
