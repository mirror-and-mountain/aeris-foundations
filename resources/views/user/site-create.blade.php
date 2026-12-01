@extends('aeris::sites.layout')
@section('title', 'Create site')
@section('content')
    @php($siteRoutePrefix = request()->routeIs('user.*') ? 'user.organizations' : 'organizations')
    <h1>Create site</h1>
    <p><a href="{{ route($siteRoutePrefix.'.show', $organization->id) }}">Back to organization</a></p>
    <p class="notice">For trusted local integration testing only. DNS, TLS, public routing and tenant isolation are not configured or verified. Do not use for production.</p>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <div x-data="{
        busy: false, complete: false, uncertain: false, message: '', errors: [],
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
                if (response.status === 202 && typeof body?.message === 'string') {
                    this.message = body.message
                    this.complete = true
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
        <a href="{{ route($siteRoutePrefix.'.show', $organization->id) }}">Return to organization</a>
    </div>
    <div class="notice error" x-cloak x-show="errors.length" role="alert">
        <strong>Could not create the site.</strong>
        <ul><template x-for="(error, index) in errors" :key="index"><li x-text="error"></li></template></ul>
    </div>
    <form class="card" method="post" action="{{ route($siteRoutePrefix.'.sites.store', $organization->id) }}"
        x-on:submit.prevent="submit($el)" x-show="!complete">
        @csrf
        <label for="title">Site title</label>
        <input id="title" name="title" maxlength="160" value="{{ old('title') }}" required>
        <label for="slug">Theme slug</label>
        <input id="slug" name="slug" maxlength="41" pattern="[a-z0-9][a-z0-9_\-]*" value="{{ old('slug') }}" required>
        <small>Used for the theme folder and worker identifier. Lowercase letters, numbers, hyphens and underscores; must be unique.</small>
        <label for="domain_id">Verified domain</label>
        <select id="domain_id" name="domain_id" @required(! $automaticDomains)>
            <option value="">{{ $automaticDomains ? 'Use an automatically provisioned vanity domain' : 'Select a verified domain' }}</option>
            @foreach ($domains as $domain)
                <option value="{{ $domain->id }}" @selected(old('domain_id') == $domain->id)>{{ $domain->hostname }}</option>
            @endforeach
        </select>
        @if ($siteRoutePrefix === 'organizations')
        <label for="worker_connection_id">Assigned worker</label>
        <select id="worker_connection_id" name="worker_connection_id" required>
            <option value="">Select an assigned worker</option>
            @foreach ($workers as $worker)
                <option value="{{ $worker->id }}" @selected(old('worker_connection_id') == $worker->id)>{{ $worker->name }}@if ($worker->server_label) — {{ $worker->server_label }}@endif</option>
            @endforeach
        </select>
        @else
            <p class="muted">Your portal operator selects the hosting worker. All environments for this site stay on that worker.</p>
        @endif
        <label for="admin_user">WordPress administrator username</label>
        <input id="admin_user" name="admin_user" maxlength="60" value="{{ old('admin_user') }}" required>
        <label for="admin_email">WordPress administrator email</label>
        <input id="admin_email" name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" required>
        <label for="password">WordPress administrator password</label>
        <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <label for="password_confirmation">Confirm password</label>
        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <button type="submit" :disabled="busy || uncertain">
            <span x-show="!busy">Request provisioning</span>
            <span class="spinner" x-cloak x-show="busy">Requesting provisioning…</span>
        </button>
        <div x-cloak x-show="busy" role="status">
            <p class="muted">Checking the domain and contacting the worker. Provisioning continues after the request is accepted.</p>
            <div class="progress-track" aria-hidden="true"></div>
        </div>
    </form>
    </div>
@endsection
