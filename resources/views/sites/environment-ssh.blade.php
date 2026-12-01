@extends('aeris::sites.layout')
@section('title', $site->title.': '.ucfirst($environment->name).' SSH')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <a href="{{ $recordUrl }}#environment-{{ $environment->id }}">{{ ucfirst($environment->name) }}</a> / <span aria-current="page">SSH settings</span></nav>
    <h1>{{ ucfirst($environment->name) }} SSH settings</h1>
    <p>Site: {{ $site->title }} &middot; Environment: {{ ucfirst($environment->name) }} &middot; Worker ID: <code>{{ $environment->worker_site_slug }}</code></p>
    @if ($errors->any())<div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if ($workerError)<p class="notice error">{{ $workerError }}</p>@endif
    @php($parameters = $routeParameters + ['environment' => $environment->id])
    @php($idle = $environment->worker_claim_confirmed && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending)
    <section class="card">
        <h2>SSH access</h2>
        @if ($connection)
            <p>SSH {{ $connection['enabled'] ? 'enabled' : 'disabled' }}. Account: <code>{{ $connection['username'] }}</code>; WordPress path: <code>{{ $connection['path'] }}</code>.</p>
            @if ($connection['port'])<p>Worker SSH port: <code>{{ $connection['port'] }}</code>. Use the worker's reachable SSH hostname or a trusted bastion.</p>@endif
            @if ($connection['host_key'])<p>Pin this host public key before connecting:</p><pre>{{ $connection['host_key'] }}</pre>@endif
            @foreach ($connection['fingerprints'] as $fingerprint)<p><code>{{ $fingerprint }}</code></p>@endforeach
        @endif
        @if (! $idle || $environment->status !== 'ready')<p class="notice">Start this environment and resolve pending worker operations before enabling SSH.</p>@endif
        <p>The portal generates an Ed25519 automation identity and stores its private key encrypted in the database. Only the public key is installed on the site. Private keys are never displayed or downloaded.</p>
        <form method="post" action="{{ route($routePrefix.'.ssh', $parameters) }}">
            @csrf @method('PUT')
            <fieldset @disabled(! $idle || $syncActive || $environment->status !== 'ready')>
                <label for="public-keys">Optional human public keys, one per line</label>
                <textarea id="public-keys" name="public_keys" rows="4" autocomplete="off" placeholder="ssh-ed25519 ...">{{ old('public_keys') }}</textarea>
                <small>Leave blank to keep existing human keys. Supplied keys replace human access only, not portal or managed-sync identities. Generate your human key locally with ssh-keygen -t ed25519.</small>
                <label>Custom human SSH port (optional)<input name="port" type="number" min="1024" max="65535"></label>
                <button>Enable SSH / update human keys</button>
            </fieldset>
        </form>
        <form method="post" action="{{ route($routePrefix.'.ssh.disable', $parameters) }}">
            @csrf @method('DELETE')
            <p>Disable all SSH access and terminate sessions, including an active portal sync. A future sync must ask permission to enable disabled SSH temporarily.</p>
            <button class="button button-danger" @disabled(! $idle)>Disable SSH and terminate sessions</button>
        </form>
        <p>Human SSH binds to worker loopback by default. Remote human access requires an operator-configured VPN, bastion or Cloudflare Access SSH route. Password login, root login and forwarding are disabled.</p>
    </section>
    <section class="card">
        <h2>Portal key rotation</h2>
        <p>Automation keys rotate automatically every 30 days. Rotation preserves SSH's enabled/disabled state and never replaces human keys.</p>
        @if ($credential)
            <p>Fingerprint: <code>{{ $credential->fingerprint }}</code> &middot; State: {{ $credential->state }}</p>
            @if ($credential->rotated_at)<p>Last rotated: {{ $credential->rotated_at->toDateTimeString() }}. Next rotation: {{ $credential->rotate_after?->toDateTimeString() }}.</p>@endif
            @if ($credential->error)<p class="notice error">{{ $credential->error }}</p>@endif
            <form method="post" action="{{ route($routePrefix.'.ssh.rotate', $parameters) }}">@csrf<button @disabled(! $idle || $syncActive)>Rotate portal key now</button></form>
        @else
            <p>No portal identity has been generated yet. Enable SSH to create one; consenting to a portal sync can also prepare its identity.</p>
        @endif
    </section>
    <p><a href="{{ $recordUrl }}#environment-{{ $environment->id }}">Back to {{ $site->title }} / {{ ucfirst($environment->name) }}</a></p>
@endsection
