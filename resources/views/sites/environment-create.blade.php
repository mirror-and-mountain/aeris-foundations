@extends('aeris::sites.layout')
@section('title', $site->title.': create environment')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <span aria-current="page">Create environment</span></nav>
    <h1>Create an environment</h1>
    <p>Give {{ $site->title }} a separate staging or production space. It will run on the same worker as development.</p>
    @if ($errors->any())<div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @php
        $root = $site->developmentEnvironment;
        $names = collect(['staging', 'production'])->reject(fn ($name) => $site->environments->contains('name', $name))->values();
        $selectedEnvironment = $names->contains(old('name')) ? old('name') : $names->first();
        $defaultAddress = $creationAddresses['vanity'][$selectedEnvironment] ?? 'http://localhost (port assigned when created)';
        $ready = $root && $root->status === 'ready' && $root->worker_claim_confirmed && ! $root->worker_action_pending && ! $root->worker_deletion_pending;
    @endphp
    @if ($addressError)
        <p class="notice error" role="alert">{{ $addressError }}</p>
        @if (str_starts_with($routePrefix, 'user.')) @include('aeris::components.support-contact') @endif
    @endif
    @if (! $ready)<p class="notice error">Start development and resolve pending worker operations before creating an environment.</p>@endif
    <section class="card">
        <p>The theme is copied from development, without Git history or secrets. WordPress content and uploads start fresh; they are not copied automatically.</p>
        <form method="post" action="{{ route($routePrefix.'.store', $routeParameters) }}" x-data="{ environment: @js($selectedEnvironment), vanityAddresses: @js($creationAddresses['vanity']) }">
            @csrf
            <fieldset @disabled(! $ready || $addressError)>
                <label>Environment<select name="name" x-model="environment">@foreach ($names as $name)<option value="{{ $name }}" @selected($selectedEnvironment === $name)>{{ ucfirst($name) }}</option>@endforeach</select></label>
                @if ($addressError)
                    <p>Site address: unavailable</p>
                @elseif ($creationAddresses['custom']->isNotEmpty())
                    <label>Site address<select name="public_url">
                        <option value="" x-text="vanityAddresses[environment]">{{ $defaultAddress }}</option>
                        @foreach ($creationAddresses['custom'] as $domain)
                            <option value="https://{{ $domain->hostname }}" @selected(old('public_url') === 'https://'.$domain->hostname)>https://{{ $domain->hostname }}</option>
                        @endforeach
                    </select></label>
                    <small>Custom domains need their DNS connection set up separately.</small>
                @else
                    <p>Site address: <span x-text="vanityAddresses[environment] || 'http://localhost (port assigned when created)'">{{ $defaultAddress }}</span></p>
                @endif
                <label>WordPress administrator username<input name="admin_user" maxlength="60" value="{{ old('admin_user', 'admin') }}" required></label>
                <label>Administrator email<input name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" required></label>
                <label>Administrator password<input name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required></label>
                <label>Confirm password<input name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required></label>
                <button>Create environment</button>
            </fieldset>
        </form>
    </section>
    <p><a href="{{ $recordUrl }}">Cancel and return to {{ $site->title }}</a></p>
@endsection
