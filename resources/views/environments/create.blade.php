@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.sites.environments.create.title', ['site' => $site->title]))
@section('content')
    @php
        $root = $site->rootEnvironment;
        $names = collect($site->entitledEnvironments())->reject(fn ($name) => $site->environments->contains('name', $name))->values();
        $selectedEnvironment = $names->contains(old('name')) ? old('name') : $names->first();
        $selectedWorker = $creationWorkers->contains('id', (int) old('worker_connection_id'))
            ? (string) old('worker_connection_id') : '';
        $defaultAddress = $creationAddresses['vanity'][$selectedEnvironment] ?? \MM\Aeris\Support\Copy::text('pages.sites.environments.create.address-unavailable');
        $ready = $root && $root->status === 'ready' && $root->worker_claim_confirmed && ! $root->worker_action_pending && ! $root->worker_deletion_pending;
        $plannedResources = \MM\Aeris\Sites\Services\ResourcePlans::valid($site->resource_plan)
            ? $site->resource_plan : \MM\Aeris\Sites\Services\ResourcePlans::profiles()['standard'];
    @endphp
    @include('aeris::sites.partials.breadcrumb', ['breadcrumbLabel' => \MM\Aeris\Support\Copy::text('pages.sites.environments.create.breadcrumb'), 'breadcrumbPage' => \MM\Aeris\Support\Copy::text('pages.sites.environments.create.create-environment-2')])
    <h1>@copy('pages.sites.environments.create.create-an-environment') @include('aeris::guides.trigger', ['guide' => 'environments.create.creation', 'title' => \MM\Aeris\Support\Copy::text('pages.guide-titles.site-environments.creation.creation.heading')])</h1>

    @include('aeris::components.notice-source', ['noticeSource' => 'environment-create', 'modelMessages' => array_filter([
        $addressError,
        ! $ready ? \MM\Aeris\Support\Copy::text('pages.sites.environments.create.start-the-original-environment-and-resolve-pending-operations-before-cre') : null,
    ])])
    <section class="card">

        <form method="post" action="{{ route($routePrefix.'.store', $routeParameters) }}"
            x-data="{ environment: @js($selectedEnvironment), worker: @js($selectedWorker), originalWorker: @js((string) $root?->worker_connection_id), resourceReady: false, workerAddresses: @js($workerAddresses) }"
            @if ($customerView)
                :action="@js(route($routePrefix.'.store', $routeParameters))"
            @else
            :action="worker === originalWorker ? @js(route($routePrefix.'.store', $routeParameters)) : @js(route($routePrefix.'.remote-seeds.store', $routeParameters))"
            @endif
            x-on:resource-allocation-status="resourceReady = $event.detail.ready">
            @csrf
            <fieldset @disabled(! $ready || $addressError)>
                <label>@copy('pages.sites.environments.create.environment')<select name="name" x-model="environment" x-on:change="resourceReady = false">@foreach ($names as $name)<option value="{{ $name }}" @selected($selectedEnvironment === $name)>{{ config('aeris-copy.pages.sites.environments.create.environment-names.'.$name, ucfirst($name)) }}</option>@endforeach</select></label>
                <div x-data="portalSizePicker(@js($commercialSizes ?? \MM\Aeris\Sites\Services\EnvironmentSizes::options()), @js($plannedResources), @js(route($routePrefix.'.create.capacity', $routeParameters)), true, @js(config('aeris-copy.forms.sites.resource-plan')))"
                    x-effect="$dispatch('resource-allocation-status', { ready: ready })">
                @include('aeris::environments.portal-size-select')
                <label>@copy('pages.sites.environments.create.worker')<select data-resource-worker :name="worker === originalWorker ? null : 'worker_connection_id'" x-model="worker" x-on:change="resourceReady = false" :disabled="!currentSize" required><option value="">@copy('pages.sites.show.worker-domain-compatibility.select-a-worker')</option>@foreach ($creationWorkers as $worker)<option value="{{ $worker->id }}">{{ $worker->name }}</option>@endforeach</select></label>
                @include('aeris::environments.portal-size-status')
                <p x-cloak x-show="worker && worker !== originalWorker">@copy('pages.sites.environments.create.remote-seed-help')</p>
                @if ($addressError)
                    <p>@copy('pages.sites.environments.create.site-address-unavailable')</p>
                @elseif ($creationAddresses['custom']->isNotEmpty())
                    <label>@copy('pages.sites.environments.create.site-address')<select name="public_url">
                        <option value="" x-text="workerAddresses[worker]?.[environment] || @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.create.address-unavailable'))">{{ $defaultAddress }}</option>
                        @foreach ($creationAddresses['custom'] as $domain)
                            <option value="https://{{ $domain->hostname }}" :disabled="!workerAddresses[worker]?.[environment]" @selected(old('public_url') === 'https://'.$domain->hostname)>https://{{ $domain->hostname }}</option>
                        @endforeach
                    </select></label>

                @else
                    <p>@copy('pages.sites.environments.create.site-address-2') <span x-text="workerAddresses[worker]?.[environment] || @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.create.address-unavailable'))">{{ $defaultAddress }}</span></p>
                @endif
                @if ($site->supports(\MM\Aeris\Applications\Capability::WORDPRESS_ADMIN))
                <div x-cloak x-show="ready && worker === originalWorker">
                <label>@copy('pages.sites.environments.create.wordpress-administrator-username')<input name="admin_user" maxlength="60" value="{{ old('admin_user', 'admin') }}" :disabled="worker !== originalWorker" required></label>
                <label>@copy('pages.sites.environments.create.administrator-email')<input name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" :disabled="worker !== originalWorker" required></label>
                <label>@copy('pages.sites.environments.create.administrator-password')<input name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" :disabled="worker !== originalWorker" required></label>
                <label>@copy('pages.sites.environments.create.confirm-password')<input name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" :disabled="worker !== originalWorker" required></label>
                </div>
                @endif
                @foreach (config('aeris-copy.forms.sites.resource-plan.services') as $service => $label)
                    @foreach (['cpu_millis', 'memory_mb'] as $unit)
                        <input type="hidden" name="resource_{{ $service }}_{{ $unit }}" :value="plan[environmentName()]?.{{ $service }}.{{ $unit }}"
                            @if (in_array($service, \MM\Aeris\Sites\Services\ResourceAllocations::DEVELOPMENT_SERVICES, true)) :disabled="environmentName() !== 'development'" @endif>
                    @endforeach
                @endforeach
                <input type="hidden" name="resource_disk_mb" :value="plan[environmentName()]?.disk_mb">
                </div>
                <p x-cloak x-show="worker && !workerAddresses[worker]?.[environment]">@copy('forms.sites.organization-creation.cloudflare-required')</p>
                <button :disabled="!resourceReady || !workerAddresses[worker]?.[environment]">@copy('pages.sites.environments.create.create-environment-2')</button>
            </fieldset>
        </form>
    </section>
    <p><a href="{{ $recordUrl }}">@copy('pages.sites.environments.create.cancel-and-return-to-value', ['value' => $site->title])</a></p>
@endsection
