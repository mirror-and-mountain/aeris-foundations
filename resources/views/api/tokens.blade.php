@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.settings.api.tokens'))
@section('content')
    @php
        $prefix = $organization === null ? 'settings.api' : 'organizations.api';
        $parameters = $organization === null ? [] : ['organization' => $organization->id];
        $categories = $organization === null ? ['users', 'workers', 'organizations', 'sites', 'domains', 'webhooks', 'demos'] : ['workers', 'organizations', 'sites', 'domains', 'webhooks'];
    @endphp
    @if ($organization === null)
        @include('aeris::settings.navigation', ['activeTab' => 'api'])
    @else
        <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a> / <span aria-current="page">@copy('pages.settings.api.title')</span></nav>
        <h1>{{ $organization->name }}: @copy('pages.settings.api.title')</h1>
        @include('aeris::organizations.navigation')
    @endif
    <div x-data="portalApiTokens(@js(config('aeris-copy.pages.settings.api')))">
        <h2>@copy('pages.settings.api.tokens')</h2>
        <p>@copy('pages.settings.api.description')</p>
        <p>{{ \MM\Aeris\Support\Copy::text($organization === null ? 'pages.settings.api.portal-boundary' : 'pages.settings.api.organization-boundary') }}</p>
        <p>@copy('pages.settings.api.base-url'): <code>{{ url('/api/v1') }}</code></p>
        <p class="notice" role="alert" x-cloak x-show="error" x-text="error"></p>
        <div class="form-actions"><button type="button" x-on:click="error = ''; $refs.create.showModal()">@copy('pages.settings.api.create')</button></div>
        <x-aeris::modal x-ref="create" aria-labelledby="create-token-title" x-on:cancel="if(busy) $event.preventDefault()">
            <div class="dialog-header"><h2 id="create-token-title">@copy('pages.settings.api.create')</h2><button class="dialog-close" type="button" x-on:click="$refs.create.close()" :disabled="busy" aria-label="@copy('pages.settings.api.cancel')">×</button></div>
            <form method="post" action="{{ route($prefix.'.store', $parameters) }}" x-on:submit.prevent="issue($el)">
                @csrf
                <label for="token-label">@copy('pages.settings.api.label')</label>
                <input id="token-label" name="label" maxlength="100" required>
                <fieldset><legend>@copy('pages.settings.api.permissions')</legend>
                    @foreach ($categories as $category)
                        <label for="permission-{{ $category }}">{{ \MM\Aeris\Support\Copy::text('pages.settings.api.'.$category) }}</label>
                        <select id="permission-{{ $category }}" name="permissions[{{ $category }}]">
                            <option value="none">@copy('pages.settings.api.none')</option>
                            @if ($category !== 'demos')<option value="read">@copy('pages.settings.api.read')</option>@endif
                            @if ($category !== 'workers' || $organization === null)<option value="write">@copy('pages.settings.api.write')</option>@endif
                        </select>
                    @endforeach
                </fieldset>
                <p class="muted">@copy('pages.settings.api.webhook-access-note')</p>
                @if ($organization === null)<p class="notice">@copy('pages.settings.api.user-write-warning')</p>@endif
                <p class="notice" role="alert" x-cloak x-show="error" x-text="error"></p>
                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.create.close()" :disabled="busy">@copy('pages.settings.api.cancel')</button><button type="submit" :disabled="busy">@copy('pages.settings.api.create')</button></div>
            </form>
        </x-aeris::modal>
        <x-aeris::modal x-ref="secret" aria-labelledby="secret-title" x-on:cancel.prevent="dismissSecret()">
            <h2 id="secret-title">@copy('pages.settings.api.secret-title')</h2>
            <p class="notice">@copy('pages.settings.api.secret-warning')</p>
            <label for="new-api-token">@copy('pages.settings.api.tokens')</label>
            <input id="new-api-token" type="text" readonly autocomplete="off" :value="secret" x-on:focus="$el.select()">
            <div class="dialog-actions"><button type="button" x-on:click="dismissSecret()">@copy('pages.settings.api.saved')</button></div>
        </x-aeris::modal>
        <div class="card table-scroll"><table class="data-table">
            <thead><tr>@foreach (['label', 'prefix', 'permissions', 'created', 'last-used', 'actions'] as $heading)<th scope="col">{{ \MM\Aeris\Support\Copy::text('pages.settings.api.'.$heading) }}</th>@endforeach</tr></thead>
            <tbody>
            @forelse ($tokens as $token)
                <tr>
                    <td>{{ $token->label }}</td><td><code>{{ $token->prefix }}…</code></td>
                    <td>@foreach ($token->abilities as $ability)@php([$category, $permission] = explode(':', $ability, 2))<div>{{ \MM\Aeris\Support\Copy::text('pages.settings.api.'.$category) }}: {{ \MM\Aeris\Support\Copy::text('pages.settings.api.'.$permission) }}</div>@endforeach</td>
                    <td>{{ $token->created_at->format('j M Y') }}</td><td>{{ $token->last_used_at?->diffForHumans() ?? \MM\Aeris\Support\Copy::text('pages.settings.api.never') }}</td>
                    <td>
                        <button type="button" class="button-secondary" x-on:click="$refs.edit{{ $token->id }}.showModal()">@copy('pages.settings.api.edit')</button>
                        <button type="button" class="button-secondary" x-on:click="error=''; $refs.rotate{{ $token->id }}.showModal()">@copy('pages.settings.api.rotate')</button>
                        <button type="button" class="button-danger" x-on:click="$refs.delete{{ $token->id }}.showModal()">@copy('pages.settings.api.delete')</button>
                        <x-aeris::modal x-ref="edit{{ $token->id }}" aria-labelledby="edit-token-{{ $token->id }}">
                            <h2 id="edit-token-{{ $token->id }}">@copy('pages.settings.api.edit')</h2>
                            <form method="post" action="{{ route($prefix.'.update', $parameters + ['token' => $token->id]) }}">
                                @csrf @method('PATCH')
                                <label for="label-{{ $token->id }}">@copy('pages.settings.api.label')</label><input id="label-{{ $token->id }}" name="label" value="{{ $token->label }}" maxlength="100" required>
                                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.edit{{ $token->id }}.close()">@copy('pages.settings.api.cancel')</button><button type="submit">@copy('pages.settings.api.save')</button></div>
                            </form>
                        </x-aeris::modal>
                        @foreach (['rotate', 'delete'] as $action)
                        <x-aeris::modal x-ref="{{ $action }}{{ $token->id }}" aria-labelledby="{{ $action }}-token-{{ $token->id }}" x-on:cancel="if(busy) $event.preventDefault()">
                            <h2 id="{{ $action }}-token-{{ $token->id }}">{{ \MM\Aeris\Support\Copy::text('pages.settings.api.'.$action) }}: {{ $token->label }}</h2>
                            <p>{{ \MM\Aeris\Support\Copy::text('pages.settings.api.'.$action.'-warning') }}</p>
                            <p class="notice" role="alert" x-cloak x-show="error" x-text="error"></p>
                            <form method="post" action="{{ route($prefix.($action === 'rotate' ? '.rotate' : '.destroy'), $parameters + ['token' => $token->id]) }}" @if ($action === 'rotate') x-on:submit.prevent="issue($el)" @else x-on:submit="if(busy) $event.preventDefault(); else busy = true" @endif>
                                @csrf @if ($action === 'delete') @method('DELETE') @endif
                                <input type="hidden" name="confirmation" value="1">
                                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.{{ $action }}{{ $token->id }}.close()" :disabled="busy">@copy('pages.settings.api.cancel')</button><button type="submit" @class(['button-danger' => $action === 'delete']) :disabled="busy">{{ \MM\Aeris\Support\Copy::text('pages.settings.api.'.$action) }}</button></div>
                            </form>
                        </x-aeris::modal>
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">@copy('pages.settings.api.empty')</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $tokens->links() }}
    </div>
@endsection
