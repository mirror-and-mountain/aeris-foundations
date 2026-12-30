@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.settings.api.tokens'))
@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'api'])
    <div x-data="portalApiTokens(@js(config('aeris-copy.pages.settings.api')))">
        <h2>@copy('pages.settings.api.tokens')</h2>
        <p>@copy('pages.settings.api.description')</p>
        <p>@copy('pages.settings.api.portal-boundary')</p>
        <p>@copy('pages.settings.api.base-url'): <code>{{ url('/api/v1') }}</code></p>
        <p class="notice" role="alert" x-cloak x-show="error" x-text="error"></p>
        <div class="form-actions"><button type="button" x-on:click="error = ''; $refs.create.showModal()">@copy('pages.settings.api.create')</button></div>
        <x-aeris::modal x-ref="create" aria-labelledby="create-token-title" x-on:cancel="if(busy) $event.preventDefault()">
            <div class="dialog-header"><h2 id="create-token-title">@copy('pages.settings.api.create')</h2><button class="dialog-close" type="button" x-on:click="$refs.create.close()" :disabled="busy" aria-label="@copy('pages.settings.api.cancel')">×</button></div>
            <form method="post" action="{{ route('settings.api.store') }}" x-on:submit.prevent="issue($el)">
                @csrf
                <label for="token-label">@copy('pages.settings.api.label')</label>
                <input id="token-label" name="label" maxlength="100" required>
                <fieldset><legend>@copy('pages.settings.api.permissions')</legend>
                    @foreach ($categories as $category)
                        <label for="permission-{{ $category }}">{{ \MM\Aeris\Support\Copy::text('pages.settings.api.'.$category) }}</label>
                        <select id="permission-{{ $category }}" name="permissions[{{ $category }}]">
                            <option value="none">@copy('pages.settings.api.none')</option>
                            <option value="read">@copy('pages.settings.api.read')</option>
                            <option value="write">@copy('pages.settings.api.write')</option>
                        </select>
                    @endforeach
                </fieldset>
                <p class="notice">@copy('pages.settings.api.user-write-warning')</p>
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
                    <td>{{ \MM\Aeris\Support\PortalLocale::date($token->created_at, 'j M Y', 'LL') }}</td><td>{{ $token->last_used_at?->diffForHumans() ?? \MM\Aeris\Support\Copy::text('pages.settings.api.never') }}</td>
                    <td>
                        <button type="button" class="button-secondary" x-on:click="$refs.edit{{ $token->id }}.showModal()">@copy('pages.settings.api.edit')</button>
                        <button type="button" class="button-secondary" x-on:click="error=''; $refs.rotate{{ $token->id }}.showModal()">@copy('pages.settings.api.rotate')</button>
                        <button type="button" class="button-danger" x-on:click="$refs.delete{{ $token->id }}.showModal()">@copy('pages.settings.api.delete')</button>
                        <x-aeris::modal x-ref="edit{{ $token->id }}" aria-labelledby="edit-token-{{ $token->id }}">
                            <h2 id="edit-token-{{ $token->id }}">@copy('pages.settings.api.edit')</h2>
                            <form method="post" action="{{ route('settings.api.update', $token->id) }}">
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
                            <form method="post" action="{{ route($action === 'rotate' ? 'settings.api.rotate' : 'settings.api.destroy', $token->id) }}" @if ($action === 'rotate') x-on:submit.prevent="issue($el)" @else x-on:submit="if(busy) $event.preventDefault(); else busy = true" @endif>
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
