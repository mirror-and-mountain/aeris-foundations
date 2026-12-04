@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('user.site-create.create-site'))
@section('content')
    @php($siteRoutePrefix = request()->routeIs('user.*') ? 'user.organizations' : 'organizations')
    <nav aria-label="@copy('user.site-create.breadcrumb')"><a href="{{ route($siteRoutePrefix.'.show', $organization->id) }}">{{ $organization->name }}</a> / <span aria-current="page">@copy('user.site-create.create-a-site')</span></nav>
    <h1>@copy('user.site-create.create-a-site') @include('aeris::guides.trigger', ['guide' => 'user.site-create.create-a-site', 'title' => \MM\Aeris\Support\Copy::text('user.site-create.create-a-site')])</h1>

    @if ($workers->isEmpty())
        <p class="notice">@copy('user.site-create.a-worker-must-be-assigned-to-this')</p>
    @else
    <div x-data="{
        busy: false, complete: false, uncertain: false, message: '', errors: [], slugEdited: @js((bool) old('slug')),
        async submit(form) {
            if (this.busy || this.complete || this.uncertain) return
            this.busy = true
            this.message = ''
            this.errors = []
            try {
                const response = await fetch(form.action, {
                    method: 'POST', body: new FormData(form),
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                })
                const json = response.headers.get('content-type')?.includes('application/json')
                const body = json ? await response.json() : null
                if (response.status === 202 && typeof body?.redirect_url === 'string' && body.redirect_url) {
                    this.complete = true
                    window.location.assign(body.redirect_url)
                } else if (response.status === 422 && body?.errors) {
                    this.errors = Object.values(body.errors).flat()
                } else {
                    this.uncertain = true
                    this.message = typeof body?.message === 'string' && response.status === 409
                        ? body.message
                        : {{ (string) \Illuminate\Support\Js::from(\MM\Aeris\Support\Copy::text('user.site-create.request-uncertain-http', ['status' => '__STATUS__'])) }}.replace('__STATUS__', response.status)
                }
            } catch (error) {
                console.error('Site creation request failed.', error)
                this.uncertain = true
                this.message = {{ (string) \Illuminate\Support\Js::from(\MM\Aeris\Support\Copy::text('user.site-create.request-uncertain')) }}
            } finally {
                if (this.errors.length || this.message) window.aerisNotify({source: 'create-site', message: this.errors.length ? this.errors : this.message, open: true})
                form.querySelector('#password').value = ''
                form.querySelector('#password_confirmation').value = ''
                this.busy = false
            }
        }
    }">
    <form class="card" method="post" action="{{ route($siteRoutePrefix.'.sites.store', $organization->id) }}"
        x-on:submit.prevent="submit($el)" x-show="!complete">
        @csrf
        <h2>@copy('user.site-create.1-your-site') @include('aeris::guides.trigger', ['guide' => 'user.site-create.site-details', 'title' => \MM\Aeris\Support\Copy::text('user.site-create.1-your-site')])</h2>
        <label for="title">@copy('user.site-create.site-name')</label>
        <input id="title" name="title" maxlength="160" value="{{ old('title') }}" required
            x-on:input="if (!slugEdited) $refs.slug.value = $event.target.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 41)">
        <label for="slug">@copy('user.site-create.short-name')</label>
        <input id="slug" name="slug" x-ref="slug" x-on:input="slugEdited = true" maxlength="41" pattern="[a-z0-9][a-z0-9_\-]*" value="{{ old('slug') }}" required>
        <label for="environment">@copy('user.site-create.first-environment')</label>
        <select id="environment" name="environment" required>
            @foreach (['development', 'staging', 'production'] as $environment)
                <option value="{{ $environment }}" @selected(old('environment', 'development') === $environment)>{{ \MM\Aeris\Support\Copy::text('user.site-create.environments.'.$environment) }}</option>
            @endforeach
        </select>
        <h2>@copy('user.site-create.2-site-address') @include('aeris::guides.trigger', ['guide' => 'user.site-create.site-address', 'title' => \MM\Aeris\Support\Copy::text('user.site-create.2-site-address')])</h2>
        @include('aeris::sites.worker-domain-compatibility', [
            'canChooseWorker' => $siteRoutePrefix === 'organizations',
            'workerCheckRoute' => $siteRoutePrefix.'.sites.workers.check',
            'workerCheckOrganization' => $organization->id,
        ])
        <h2>@copy('user.site-create.3-wordpress-administrator') @include('aeris::guides.trigger', ['guide' => 'user.site-create.3-wordpress-administrator', 'title' => \MM\Aeris\Support\Copy::text('user.site-create.3-wordpress-administrator')])</h2>

        <label for="admin_user">@copy('user.site-create.wordpress-administrator-username')</label>
        <input id="admin_user" name="admin_user" maxlength="60" value="{{ old('admin_user') }}" required>
        <label for="admin_email">@copy('user.site-create.wordpress-administrator-email')</label>
        <input id="admin_email" name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" required>
        <label for="password">@copy('user.site-create.wordpress-administrator-password')</label>
        <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <label for="password_confirmation">@copy('user.site-create.confirm-password')</label>
        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <button type="submit" :disabled="busy || uncertain">
            <span x-show="!busy">@copy('user.site-create.create-site')</span>
            <span class="spinner" x-cloak x-show="busy">@copy('user.site-create.creating-site')</span>
        </button>
        <div x-cloak x-show="busy" role="status">
            <p class="muted">@copy('user.site-create.checking-your-choices-and-contacting-the-worker')</p>
            <div class="progress-track" aria-hidden="true"></div>
        </div>
    </form>
    </div>
    @endif
@endsection
