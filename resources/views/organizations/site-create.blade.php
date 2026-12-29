@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.create-site'))
@section('content')
    @php($siteRoutePrefix = 'organizations')
    <nav class="breadcrumb" aria-label="@copy('forms.sites.organization-creation.breadcrumb')"><a href="{{ route($siteRoutePrefix.'.show', $organization->id) }}">{{ $organization->name }}</a> / <span aria-current="page">@copy('forms.sites.organization-creation.create-a-site')</span></nav>
    <h1>{{ $creationForm->title }} @include('aeris::guides.trigger', ['guide' => 'organizations.site-create.create-a-site', 'title' => \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.create-a-site')])</h1>

    @if ($workers->isEmpty())
        <p class="notice">@copy('forms.sites.organization-creation.a-worker-must-be-assigned-to-this')</p>
    @elseif (! $automaticDomains)
        <p class="notice">@copy('forms.sites.organization-creation.cloudflare-required')</p>
    @else
    @php($administratorApplications = collect($applications)->map->id()->filter(fn ($id) => app(\MM\Aeris\Applications\ApplicationRegistry::class)->requiresAdministrator($id))->values())
    <div x-data="{
        application: @js(old('application', collect($applications)->first()?->id())), administratorApplications: @js($administratorApplications),
        busy: false, complete: false, uncertain: false, resourceReady: false, message: '', errors: [], slugEdited: @js((bool) old('slug')), environment: @js(old('environment', 'development')),
        async submit(form) {
            if (this.busy || this.complete || this.uncertain || !this.resourceReady) return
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
                        : {{ (string) \Illuminate\Support\Js::from(\MM\Aeris\Support\Copy::text('forms.sites.organization-creation.request-uncertain-http', ['status' => '__STATUS__'])) }}.replace('__STATUS__', response.status)
                }
            } catch (error) {
                console.error('Site creation request failed.', error)
                this.uncertain = true
                this.message = {{ (string) \Illuminate\Support\Js::from(\MM\Aeris\Support\Copy::text('forms.sites.organization-creation.request-uncertain')) }}
            } finally {
                if (this.errors.length || this.message) window.aerisNotify({source: 'create-site', message: this.errors.length ? this.errors : this.message, open: true})
                form.querySelectorAll('#password, #password_confirmation').forEach((input) => input.value = '')
                this.busy = false
            }
        }
    }" x-on:resource-plan-status="resourceReady = $event.detail.ready">
    <form class="card" method="post" action="{{ route($siteRoutePrefix.'.sites.store', $organization->id) }}"
        x-on:submit.prevent="submit($el)" x-show="!complete">
        @csrf
        <label for="environment">@copy('forms.sites.organization-creation.first-environment')</label>
        <select id="environment" name="environment" x-model="environment" required>
            @foreach (['development', 'staging', 'production'] as $environment)
                <option value="{{ $environment }}" @selected(old('environment', 'development') === $environment)>{{ \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$environment) }}</option>
            @endforeach
        </select>
        @php($sizePlan = \MM\Aeris\Sites\Services\ResourcePlans::profiles()['standard'])
        @php($sizeEndpoints = $workers->mapWithKeys(fn ($candidate) => [$candidate->id => route('organizations.sites.workers.capacity', [$organization->id, $candidate->id])]))
        <div x-data="portalSizePicker(@js(\MM\Aeris\Sites\Services\EnvironmentSizes::options()), @js($sizePlan), @js($sizeEndpoints), false, @js(config('aeris-copy.forms.sites.resource-plan')))"
            x-effect="$dispatch('resource-plan-status', { ready: ready })">
        <input type="hidden" name="resource_plan" :value="JSON.stringify(plan)">
        @include('aeris::environments.portal-size-select')
        @include('aeris::integrations.cloudflare.worker-compatibility', [
            'canChooseWorker' => $siteRoutePrefix === 'organizations',
            'requireSizeBeforeWorker' => true,
            'workerCheckRoute' => $siteRoutePrefix.'.sites.workers.check',
            'workerCheckOrganization' => $organization->id,
        ])
        @include('aeris::environments.portal-size-status')
        <div x-cloak x-show="ready">
        <section class="form-section">
        <h2>@copy('forms.sites.organization-creation.site-information') @include('aeris::guides.trigger', ['guide' => 'organizations.site-create.site-details', 'title' => \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.site-information')])</h2>
        @if (count($applications) > 1)
        <label for="application">@copy('forms.sites.organization-creation.application')</label>
        <select id="application" name="application" x-model="application" required>
            @foreach ($applications as $application)
            <option value="{{ $application->id() }}" @selected(old('application') === $application->id())>{{ $application->label() }}</option>
            @endforeach
        </select>
        @endif
        <label for="title">@copy('forms.sites.organization-creation.site-name')</label>
        <input id="title" name="title" maxlength="160" value="{{ old('title') }}" required
            x-on:input="if (!slugEdited) $refs.slug.value = $event.target.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 41)">
        <label for="slug">@copy('forms.sites.organization-creation.short-name')</label>
        <input id="slug" name="slug" x-ref="slug" x-on:input="slugEdited = true" maxlength="41" pattern="[a-z0-9][a-z0-9_\-]*" value="{{ old('slug') }}" required>
        @include('aeris::sites.partials.hosting-zone-select')
        @include('aeris::sites.partials.backup-location-select')
        </section>
        <template x-if="administratorApplications.includes(application)">
        <section class="form-section">
        <h2>@copy('forms.sites.organization-creation.wordpress-administrator') @include('aeris::guides.trigger', ['guide' => 'organizations.site-create.3-wordpress-administrator', 'title' => \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.wordpress-administrator')])</h2>

        <label for="admin_user">@copy('forms.sites.organization-creation.wordpress-administrator-username')</label>
        <input id="admin_user" name="admin_user" maxlength="60" value="{{ old('admin_user') }}" required>
        <label for="admin_email">@copy('forms.sites.organization-creation.wordpress-administrator-email')</label>
        <input id="admin_email" name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" required>
        <label for="password">@copy('forms.sites.organization-creation.wordpress-administrator-password')</label>
        <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <label for="password_confirmation">@copy('forms.sites.organization-creation.confirm-password')</label>
        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        </section>
        </template>
        </div>
        </div>
        @include('aeris::forms.fields', ['form' => 'site', 'operation' => 'create', 'record' => null])
        <button type="submit" :disabled="busy || uncertain || !resourceReady">
            <span x-show="!busy">@copy('forms.sites.organization-creation.create-site')</span>
            <span class="spinner" x-cloak x-show="busy">@copy('forms.sites.organization-creation.creating-site')</span>
        </button>
        <div x-cloak x-show="busy" role="status">
            <p class="muted">@copy('forms.sites.organization-creation.checking-your-choices-and-contacting-the-worker')</p>
            <div class="progress-track" aria-hidden="true"></div>
        </div>
    </form>
    </div>
    @endif
@endsection
