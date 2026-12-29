@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.settings.webhooks.title'))
@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'webhooks'])
    <nav class="breadcrumb" aria-label="@copy('pages.settings.webhooks.title')"><a href="{{ route('settings.webhooks') }}">@copy('pages.settings.webhooks.back')</a> / <span aria-current="page">{{ $endpoint->label !== '' ? $endpoint->label : $endpoint->url }}</span></nav>
    <div x-data x-init="@if ($errors->hasAny(['url', 'label', 'events', 'events.*'])) $refs.edit.showModal() @endif">
        <x-aeris::card>
            <h2>@copy('pages.settings.webhooks.details') <span class="status status-{{ $endpoint->enabled ? 'ready' : 'stopped' }}">{{ \MM\Aeris\Support\Copy::text('pages.settings.webhooks.status-'.($endpoint->enabled ? 'enabled' : 'disabled')) }}</span></h2>
            <dl class="definition-list">
                <dt>@copy('pages.settings.webhooks.url')</dt><dd><code>{{ $endpoint->url }}</code></dd>
                @if ($endpoint->label !== '')<dt>@copy('pages.settings.webhooks.label')</dt><dd>{{ $endpoint->label }}</dd>@endif
                <dt>@copy('pages.settings.webhooks.events')</dt><dd>@foreach ($endpoint->events as $event)<div><code>{{ $event }}</code></div>@endforeach</dd>
            </dl>
            <div class="form-actions">
                <button type="button" class="button-secondary" x-on:click="$refs.edit.showModal()">@copy('pages.settings.webhooks.edit')</button>
                <form method="post" action="{{ route('settings.webhooks.update', $endpoint->id) }}">
                    @csrf @method('PATCH')
                    <input type="hidden" name="enabled" value="{{ $endpoint->enabled ? 0 : 1 }}">
                    <button type="submit" class="button-secondary">{{ \MM\Aeris\Support\Copy::text('pages.settings.webhooks.'.($endpoint->enabled ? 'disable' : 'enable')) }}</button>
                </form>
                <button type="button" class="button-danger" x-on:click="$refs.delete.showModal()">@copy('pages.settings.webhooks.delete')</button>
            </div>
        </x-aeris::card>
        <x-aeris::modal x-ref="edit" aria-labelledby="edit-webhook-title">
            <div class="dialog-header"><h2 id="edit-webhook-title">@copy('pages.settings.webhooks.edit')</h2><button class="dialog-close" type="button" x-on:click="$refs.edit.close()" aria-label="@copy('pages.settings.webhooks.cancel')">×</button></div>
            <form method="post" action="{{ route('settings.webhooks.update', $endpoint->id) }}">
                @csrf @method('PATCH')
                @include('aeris::webhooks.form', ['prefix' => 'edit-webhook', 'endpoint' => $endpoint])
                <label class="checkbox-label"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $endpoint->enabled))> @copy('pages.settings.webhooks.enabled')</label>
                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.edit.close()">@copy('pages.settings.webhooks.cancel')</button><button type="submit">@copy('pages.settings.webhooks.save')</button></div>
            </form>
        </x-aeris::modal>
        <x-aeris::modal x-ref="delete" aria-labelledby="delete-webhook-title">
            <h2 id="delete-webhook-title">@copy('pages.settings.webhooks.delete')</h2>
            <p>@copy('pages.settings.webhooks.delete-warning')</p>
            <form method="post" action="{{ route('settings.webhooks.destroy', $endpoint->id) }}">
                @csrf @method('DELETE')
                <input type="hidden" name="confirmation" value="1">
                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.delete.close()">@copy('pages.settings.webhooks.cancel')</button><button type="submit" class="button-danger">@copy('pages.settings.webhooks.delete')</button></div>
            </form>
        </x-aeris::modal>

        <x-aeris::card>
            <div x-data="portalWebhookSecret(@js(route('settings.webhooks.secret', $endpoint->id)), @js(csrf_token()), @js(collect(['reveal', 'hide', 'copy', 'copied', 'reveal-failed'])->mapWithKeys(fn ($key) => [$key => \MM\Aeris\Support\Copy::text('pages.settings.webhooks.'.$key)])))">
                <h2>@copy('pages.settings.webhooks.secret')</h2>
                <p>@copy('pages.settings.webhooks.secret-help')</p>
                <div class="form-actions">
                    <input id="webhook-secret" type="text" readonly autocomplete="off" aria-label="@copy('pages.settings.webhooks.secret')"
                        :value="secret === '' ? 'aeris_wh_' + '•'.repeat(24) : secret" x-on:focus="secret !== '' && $el.select()">
                    <button type="button" class="button-secondary" x-on:click="toggle()" :disabled="busy" x-text="secret === '' ? copy.reveal : copy.hide">@copy('pages.settings.webhooks.reveal')</button>
                    <button type="button" class="button-secondary" x-cloak x-show="secret !== ''" x-on:click="copySecret()" x-text="copied ? copy.copied : copy.copy">@copy('pages.settings.webhooks.copy')</button>
                    <button type="button" class="button-secondary" x-on:click="$refs.roll.showModal()">@copy('pages.settings.webhooks.roll')</button>
                </div>
                <p class="notice" role="alert" x-cloak x-show="error" x-text="error"></p>
                <x-aeris::modal x-ref="roll" aria-labelledby="roll-webhook-title">
                    <h2 id="roll-webhook-title">@copy('pages.settings.webhooks.roll')</h2>
                    <p>@copy('pages.settings.webhooks.roll-warning')</p>
                    <form method="post" action="{{ route('settings.webhooks.roll', $endpoint->id) }}">
                        @csrf
                        <input type="hidden" name="confirmation" value="1">
                        <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.roll.close()">@copy('pages.settings.webhooks.cancel')</button><button type="submit" class="button-danger">@copy('pages.settings.webhooks.roll')</button></div>
                    </form>
                </x-aeris::modal>
            </div>
            <h3>@copy('pages.settings.webhooks.verify')</h3>
            <p>@copy('pages.settings.webhooks.verify-description')</p>
            <pre><code>$expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $signingSecret);
hash_equals($expected, $signature);</code></pre>
            <p>@copy('pages.settings.webhooks.verify-headers')</p>
        </x-aeris::card>

        <h2>@copy('pages.settings.webhooks.deliveries')</h2>
        @error('delivery')<p class="notice" role="alert">{{ $message }}</p>@enderror
        <div class="card table-scroll"><table class="data-table">
            <thead><tr>
                @foreach (['event', 'event-id', 'state', 'attempts', 'response', 'time'] as $heading)<th scope="col">{{ \MM\Aeris\Support\Copy::text('pages.settings.webhooks.'.$heading) }}</th>@endforeach
                <th scope="col"><span class="sr-only">@copy('pages.settings.webhooks.retry')</span></th>
            </tr></thead>
            <tbody>
            @forelse ($deliveries as $delivery)
                <tr>
                    <td><code>{{ $eventTypes[$delivery->webhook_event_id] ?? '' }}</code></td>
                    <td><code>{{ $delivery->webhook_event_id }}</code></td>
                    <td><span class="status status-{{ match ($delivery->state) { 'delivered' => 'ready', 'pending' => 'provisioning', default => 'failed' } }}">{{ \MM\Aeris\Support\Copy::text('pages.settings.webhooks.states.'.$delivery->state) }}</span></td>
                    <td>{{ $delivery->attempts }}</td>
                    <td>{{ $delivery->http_status ?? '' }} @if ($delivery->error)<div class="muted">{{ $delivery->error }}</div>@endif</td>
                    <td>{{ $delivery->created_at?->diffForHumans() }}</td>
                    <td>
                        @if (in_array($delivery->state, ['failed', 'cancelled'], true))
                            <form method="post" action="{{ route('settings.webhooks.retry', [$endpoint->id, $delivery->id]) }}">
                                @csrf
                                <button type="submit" class="button-secondary">@copy('pages.settings.webhooks.retry')</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">@copy('pages.settings.webhooks.deliveries-empty')</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $deliveries->links() }}
    </div>
@endsection
