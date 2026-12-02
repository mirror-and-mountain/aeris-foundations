@extends('aeris::sites.layout')

@section('title', 'Build worker bundle')

@section('content')
    <h1>Build worker bundle</h1>
    <p>Build a private installer from a published aeris-worker version tag. The worker is registered only after a successful build. Installation does not contact this portal: the portal must be able to reach the worker's HTTPS API.</p>
    <p>Protect this download: it contains the worker private key and bearer token. Store it securely, run install.sh on the selected host, then return to <a href="{{ route('workers.index') }}">Worker connections</a> and select Test connection. Registration alone does not verify connectivity.</p>
    <p>The build runs on the worker-bundles queue; the next page polls its status. Ready downloads expire after 15 minutes and can be claimed only once. Server and portal certificates are valid for 825 days; renewal for an existing connection is not yet supported. An interrupted download leaves an unverified connection: remove that unused connection and rebuild under a new name.</p>
    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <form method="post" action="{{ route('workers.bundle.store') }}">
        @csrf
        <label for="name">Worker name</label>
        <input id="name" name="name" maxlength="100" required value="{{ old('name') }}">
        <label for="url">Reachable HTTPS worker URL, including API port</label>
        <input id="url" name="url" type="url" placeholder="https://worker.example.com:8443" required value="{{ old('url') }}">
        <p>The certificate matches this hostname or IP. The bundle listens on 0.0.0.0 at this port (443 if omitted). Ports below 1024 may require elevated privileges.</p>
        <label for="version">Source version tag</label>
        <input id="version" name="version" placeholder="v1.2.3" maxlength="100" required value="{{ old('version') }}">
        <label for="os">Operating system</label>
        <select id="os" name="os"><option value="linux">Linux</option><option value="darwin">macOS</option></select>
        <label for="arch">Architecture</label>
        <select id="arch" name="arch"><option value="amd64">amd64 (Intel / AMD)</option><option value="arm64">arm64 (Apple Silicon / ARM)</option></select>
        <button type="submit">Queue private bundle build</button>
    </form>
@endsection
