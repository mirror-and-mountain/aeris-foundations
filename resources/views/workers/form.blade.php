@extends('aeris::sites.layout')

@section('title', $worker->exists ? \MM\Aeris\Support\Copy::text('workers.form.text-edit-worker') : \MM\Aeris\Support\Copy::text('workers.form.text-add-a-worker'))

@section('content')
    <p><a href="{{ route('workers.index') }}" wire:navigate>@copy('workers.form.a-worker-connections')</a></p>
    <h1>{{ $worker->exists ? \MM\Aeris\Support\Copy::text('workers.form.text-edit-worker') : \MM\Aeris\Support\Copy::text('workers.form.text-add-a-worker') }}</h1>
    <form class="card" method="post" action="{{ $worker->exists ? route('workers.update', $worker) : route('workers.store') }}">
        @csrf
        @if ($worker->exists) @method('PUT') @endif
        <h2>@copy('workers.form.text-connection-details') @include('aeris::guides.trigger', ['guide' => 'workers.form.connection', 'title' => \MM\Aeris\Support\Copy::text('workers.form.text-connection-details')])</h2>
        <label for="name">@copy('workers.form.label-name')</label>
        <input id="name" name="name" value="{{ old('name', $worker->name) }}" maxlength="100" required>
        <label for="server_label">@copy('workers.form.label-server-label-optional')</label>
        <input id="server_label" name="server_label" value="{{ old('server_label', $worker->server_label) }}" maxlength="120">
        <label for="tags">@copy('workers.form.label-tags-optional')</label>
        <input id="tags" name="tags" value="{{ old('tags', implode(', ', $worker->tags ?? [])) }}" maxlength="395">
        <label for="url">@copy('workers.form.label-worker-url')</label>
        <input id="url" name="url" type="url" value="{{ old('url', $worker->url) }}" maxlength="2048" required>
        <label for="password">@copy('workers.form.label-worker-api-token')</label>
        <input id="password" name="password" type="password" minlength="32" maxlength="1024" autocomplete="new-password" @required(! $worker->exists)>
        <button class="button" type="submit">@copy('workers.form.button-save-connection')</button>
    </form>
@endsection
