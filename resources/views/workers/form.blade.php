@extends('aeris::sites.layout')

@section('title', $worker->exists ? 'Edit worker' : 'Add a worker')

@section('content')
    <p><a href="{{ route('workers.index') }}" wire:navigate>← Worker connections</a></p>
    <h1>{{ $worker->exists ? 'Edit worker' : 'Add a worker' }}</h1>
    <p class="muted">Workers require HTTPS in hosted mode. Their API token is encrypted and never displayed after saving. Bundles generate private per-worker mTLS credentials; separately registered workers use system TLS trust.</p>
    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <form class="card" method="post" action="{{ $worker->exists ? route('workers.update', $worker) : route('workers.store') }}">
        @csrf
        @if ($worker->exists) @method('PUT') @endif
        <label for="name">Name</label>
        <input id="name" name="name" value="{{ old('name', $worker->name) }}" maxlength="100" required>
        <label for="server_label">Server label (optional)</label>
        <input id="server_label" name="server_label" value="{{ old('server_label', $worker->server_label) }}" maxlength="120">
        <small>An operator-supplied label, not a verified server identity.</small>
        <label for="tags">Tags (optional)</label>
        <input id="tags" name="tags" value="{{ old('tags', implode(', ', $worker->tags ?? [])) }}" maxlength="395">
        <small>Comma-separated labels, such as shared, dedicated, uk. Tags do not allocate workers or enforce isolation.</small>
        <label for="url">Worker URL</label>
        <input id="url" name="url" type="url" value="{{ old('url', $worker->url) }}" maxlength="2048" required>
        <label for="password">Worker API token</label>
        <input id="password" name="password" type="password" minlength="32" maxlength="1024" autocomplete="new-password" @required(! $worker->exists)>
        <small>{{ $worker->exists ? 'Leave blank to keep the current token. A new token is required if the URL changes.' : 'At least 32 characters.' }}</small>
        <button class="button" type="submit">Save connection</button>
    </form>
@endsection
