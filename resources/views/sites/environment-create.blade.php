@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('sites.environment-create.title', ['site' => $site->title]))
@section('content')
    @php
        $root = $site->rootEnvironment;
        $names = collect(['development', 'staging', 'production'])->reject(fn ($name) => $site->environments->contains('name', $name))->values();
        $selectedEnvironment = $names->contains(old('name')) ? old('name') : $names->first();
        $defaultAddress = $creationAddresses['vanity'][$selectedEnvironment] ?? \MM\Aeris\Support\Copy::text('sites.environment-create.http-localhost-port-assigned-when-created');
        $ready = $root && $root->status === 'ready' && $root->worker_claim_confirmed && ! $root->worker_action_pending && ! $root->worker_deletion_pending;
    @endphp
    <nav aria-label="@copy('sites.environment-create.breadcrumb')"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <span aria-current="page">@copy('sites.environment-create.create-environment-2')</span></nav>
    <h1>@copy('sites.environment-create.create-an-environment') @include('aeris::guides.trigger', ['guide' => 'sites.environment-create.creation', 'title' => \MM\Aeris\Support\Copy::text('sites.environment-create.guide.creation.heading')])</h1>

    @include('aeris::components.notice-source', ['noticeSource' => 'environment-create', 'modelMessages' => array_filter([
        $addressError,
        ! $ready ? \MM\Aeris\Support\Copy::text('sites.environment-create.start-the-original-environment-and-resolve-pending-operations-before-cre') : null,
    ])])
    <section class="card">

        <form method="post" action="{{ route($routePrefix.'.store', $routeParameters) }}" x-data="{ environment: @js($selectedEnvironment), vanityAddresses: @js($creationAddresses['vanity']) }">
            @csrf
            <fieldset @disabled(! $ready || $addressError)>
                <label>@copy('sites.environment-create.environment')<select name="name" x-model="environment">@foreach ($names as $name)<option value="{{ $name }}" @selected($selectedEnvironment === $name)>{{ config('aeris-copy.sites.environment-create.environment-names.'.$name, ucfirst($name)) }}</option>@endforeach</select></label>
                @if ($addressError)
                    <p>@copy('sites.environment-create.site-address-unavailable')</p>
                @elseif ($creationAddresses['custom']->isNotEmpty())
                    <label>@copy('sites.environment-create.site-address')<select name="public_url">
                        <option value="" x-text="vanityAddresses[environment]">{{ $defaultAddress }}</option>
                        @foreach ($creationAddresses['custom'] as $domain)
                            <option value="https://{{ $domain->hostname }}" @selected(old('public_url') === 'https://'.$domain->hostname)>https://{{ $domain->hostname }}</option>
                        @endforeach
                    </select></label>

                @else
                    <p>@copy('sites.environment-create.site-address-2') <span x-text="vanityAddresses[environment] || @js(\MM\Aeris\Support\Copy::text('sites.environment-create.http-localhost-port-assigned-when-created'))">{{ $defaultAddress }}</span></p>
                @endif
                <label>@copy('sites.environment-create.wordpress-administrator-username')<input name="admin_user" maxlength="60" value="{{ old('admin_user', 'admin') }}" required></label>
                <label>@copy('sites.environment-create.administrator-email')<input name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" required></label>
                <label>@copy('sites.environment-create.administrator-password')<input name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required></label>
                <label>@copy('sites.environment-create.confirm-password')<input name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required></label>
                <button>@copy('sites.environment-create.create-environment-2')</button>
            </fieldset>
        </form>
    </section>
    <p><a href="{{ $recordUrl }}">@copy('sites.environment-create.cancel-and-return-to-value', ['value' => $site->title])</a></p>
@endsection
