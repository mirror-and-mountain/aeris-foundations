@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.settings.webhooks.title'))
@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'webhooks'])
    <div x-data x-init="@if ($errors->any()) $refs.create.showModal() @endif">
        <h2>@copy('pages.settings.webhooks.endpoints')</h2>
        <p>@copy('pages.settings.webhooks.description')</p>
        <div class="form-actions"><button type="button" x-on:click="$refs.create.showModal()">@copy('pages.settings.webhooks.add')</button></div>
        <x-aeris::modal x-ref="create" aria-labelledby="create-webhook-title">
            <div class="dialog-header"><h2 id="create-webhook-title">@copy('pages.settings.webhooks.add')</h2><button class="dialog-close" type="button" x-on:click="$refs.create.close()" aria-label="@copy('pages.settings.webhooks.cancel')">×</button></div>
            <form method="post" action="{{ route('settings.webhooks.store') }}">
                @csrf
                @include('aeris::webhooks.form', ['prefix' => 'create-webhook', 'endpoint' => null])
                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.create.close()">@copy('pages.settings.webhooks.cancel')</button><button type="submit">@copy('pages.settings.webhooks.add')</button></div>
            </form>
        </x-aeris::modal>
        <div class="card table-scroll"><table class="data-table">
            <thead><tr>
                <th scope="col">@copy('pages.settings.webhooks.url')</th>
                <th scope="col">@copy('pages.settings.webhooks.label')</th>
                <th scope="col">@copy('pages.settings.webhooks.events')</th>
                <th scope="col">@copy('pages.settings.webhooks.status')</th>
                <th scope="col"><span class="sr-only">@copy('pages.settings.webhooks.view')</span></th>
            </tr></thead>
            <tbody>
            @forelse ($endpoints as $endpoint)
                <tr>
                    <td><code>{{ $endpoint->url }}</code></td>
                    <td>{{ $endpoint->label }}</td>
                    <td>@copy('pages.settings.webhooks.event-count', ['count' => count($endpoint->events)])</td>
                    <td><span class="status status-{{ $endpoint->enabled ? 'ready' : 'stopped' }}">{{ \MM\Aeris\Support\Copy::text('pages.settings.webhooks.status-'.($endpoint->enabled ? 'enabled' : 'disabled')) }}</span></td>
                    <td><a href="{{ route('settings.webhooks.show', $endpoint->id) }}">@copy('pages.settings.webhooks.view')</a></td>
                </tr>
            @empty
                <tr><td colspan="5">@copy('pages.settings.webhooks.empty')</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
@endsection
