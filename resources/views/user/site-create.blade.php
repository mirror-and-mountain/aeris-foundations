@extends('aeris::sites.layout')
@section('title', 'Create site')
@section('content')
    @php($siteRoutePrefix = request()->routeIs('user.*') ? 'user.organizations' : 'organizations')
    <nav aria-label="Breadcrumb"><a href="{{ route($siteRoutePrefix.'.show', $organization->id) }}">{{ $organization->name }}</a> / <span aria-current="page">Create a site</span></nav>
    <h1>Create a site</h1>
    <p>Tell us about your site and choose its first WordPress administrator. We'll create a development environment to get you started.</p>
    <p class="notice">For trusted local integration testing only, not production. Public routing and tenant isolation are not verified; check DNS and certificates before sharing a site.</p>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    @if ($workers->isEmpty())
        <p class="notice">A worker must be assigned to this organization before a site can be created. Contact your portal operator.</p>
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
                        : 'The request could not be confirmed (HTTP ' + response.status + '). Return to the organization and inspect the site before retrying.'
                }
            } catch (error) {
                console.error('Site creation request failed.', error)
                this.uncertain = true
                this.message = 'The request could not be confirmed. Return to the organization and inspect the site before retrying.'
            } finally {
                form.querySelector('#password').value = ''
                form.querySelector('#password_confirmation').value = ''
                this.busy = false
            }
        }
    }">
    <div class="notice" x-cloak x-show="message" :class="{ 'error': uncertain }" role="status">
        <p x-text="message"></p>
        <a x-show="uncertain" href="{{ route($siteRoutePrefix.'.show', $organization->id) }}">Return to organization</a>
    </div>
    <div class="notice error" x-cloak x-show="errors.length" role="alert">
        <strong>Could not create the site.</strong>
        <ul><template x-for="(error, index) in errors" :key="index"><li x-text="error"></li></template></ul>
    </div>
    <form class="card" method="post" action="{{ route($siteRoutePrefix.'.sites.store', $organization->id) }}"
        x-on:submit.prevent="submit($el)" x-show="!complete">
        @csrf
        <h2>1. Your site</h2>
        <label for="title">Site name</label>
        <input id="title" name="title" maxlength="160" value="{{ old('title') }}" required
            x-on:input="if (!slugEdited) $refs.slug.value = $event.target.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 41)">
        <label for="slug">Short name</label>
        <input id="slug" name="slug" x-ref="slug" x-on:input="slugEdited = true" maxlength="41" pattern="[a-z0-9][a-z0-9_\-]*" value="{{ old('slug') }}" required aria-describedby="site-slug-help">
        <small id="site-slug-help">A unique name used for the site and theme. Use lowercase letters, numbers, hyphens or underscores.</small>
        <h2>2. Site address</h2>
        @if ($automaticDomains)
            <p>We'll set up a site address for you. You can connect a domain you own and change the address later.</p>
        @else
            <label for="domain_id">Verified domain</label>
            <select id="domain_id" name="domain_id">
                <option value="">Use a worker-local address</option>
                @foreach ($domains as $domain)
                    <option value="{{ $domain->id }}" @selected(old('domain_id') == $domain->id)>{{ $domain->hostname }}</option>
                @endforeach
            </select>
            <small>A worker-local address works in a browser on the worker host. If you choose a domain, ask your portal administrator to configure DNS, TLS and routing for it before you create the site.</small>
        @endif
        @if ($siteRoutePrefix === 'organizations')
        <label for="worker_connection_id">Assigned worker</label>
        <select id="worker_connection_id" name="worker_connection_id" required>
            <option value="">Select an assigned worker</option>
            @foreach ($workers as $worker)
                <option value="{{ $worker->id }}" @selected(old('worker_connection_id') == $worker->id)>{{ $worker->name }}@if ($worker->server_label) — {{ $worker->server_label }}@endif</option>
            @endforeach
        </select>
        @else
            <p class="muted">Your portal administrator provides the worker that runs this site.</p>
        @endif
        <h2>3. WordPress administrator</h2>
        <p>These details are for signing in to WordPress, not the portal.</p>
        <label for="admin_user">WordPress administrator username</label>
        <input id="admin_user" name="admin_user" maxlength="60" value="{{ old('admin_user') }}" required>
        <label for="admin_email">WordPress administrator email</label>
        <input id="admin_email" name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" required>
        <label for="password">WordPress administrator password</label>
        <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <label for="password_confirmation">Confirm password</label>
        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <button type="submit" :disabled="busy || uncertain">
            <span x-show="!busy">Create site</span>
            <span class="spinner" x-cloak x-show="busy">Creating site…</span>
        </button>
        <div x-cloak x-show="busy" role="status">
            <p class="muted">Checking your choices and contacting the worker. Site creation continues after the request is accepted.</p>
            <div class="progress-track" aria-hidden="true"></div>
        </div>
    </form>
    </div>
    @endif
@endsection
