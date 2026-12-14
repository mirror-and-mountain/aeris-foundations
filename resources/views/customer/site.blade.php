@extends('aeris::layouts.customer')
@section('title', $site->title)
@section('content')
    @include('aeris::sites.partials.record-content')
    @if ($organization->allow_customer_ssh && $canManageSites && $development)
        <section class="card">
            <h2>@copy('pages.customer-portals.ssh-title')</h2>
            <p>@copy('pages.customer-portals.ssh-own-keys')</p>
            @if ($development->ssh_reconcile_pending)<p class="notice">@copy('pages.shared.issues.reasons.customer-ssh')</p>@endif
            @if ($sshStatus && $sshStatus['enabled'] && ! $sshStatus['interrupted'] && $sshHost && ! $development->ssh_reconcile_pending)
                <p>Host: {{ $sshHost }} · Port: {{ $sshStatus['port'] }} · User: {{ $sshStatus['username'] }}</p>
                <p>Host key: <code>{{ $sshStatus['host_key'] }}</code></p>
                <p>Verify this host key before connecting. SSH closes automatically after inactivity.</p>
            @elseif (! $sshStatus)
                <p class="notice">SSH status is unavailable.</p>
            @else
                <p>SSH is not confirmed active.</p>
            @endif
            <form method="post" enctype="multipart/form-data" action="{{ route('customer.sites.ssh', [$organization->id, $site->id]) }}">
                @csrf @method('PUT')
                <label for="customer-ssh-keys">@copy('pages.customer-portals.ssh-your-keys')</label>
                <textarea id="customer-ssh-keys" name="public_keys" rows="4" autocomplete="off" spellcheck="false">{{ implode("\n", $sshKeys) }}</textarea>
                <label for="customer-ssh-files">@copy('pages.customer-portals.ssh-upload')</label>
                <input id="customer-ssh-files" type="file" name="public_key_files[]" accept=".pub,text/plain" multiple>
                <p>@copy('pages.customer-portals.ssh-remove-help')</p>
                <button type="submit">@copy('pages.customer-portals.ssh-save')</button>
            </form>
        </section>
    @endif
@endsection
