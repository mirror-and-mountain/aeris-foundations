@extends('aeris::layouts.customer')
@section('title', $site->title)
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> / {{ $site->title }}</nav>
    <h1>{{ $site->title }}</h1>
    <div class="card table-scroll"><table><thead><tr><th scope="col">@copy('pages.customer-portals.environment')</th><th scope="col">@copy('pages.customer-portals.status')</th><th scope="col">@copy('pages.customer-portals.address')</th>@if ($membership->role === 'owner')<th scope="col">@copy('pages.customer-portals.billing-actions')</th>@endif</tr></thead><tbody>
        @forelse ($site->environments as $environment)
            <tr><td>{{ ucfirst($environment->name) }}</td><td>{{ $environment->status }}</td><td>@if ($environment->url)<a href="{{ $environment->url }}" rel="noopener noreferrer">{{ $environment->url }}</a>@else — @endif</td>@if ($membership->role === 'owner')<td><a href="{{ route('customer.environment-domain.show', [$organization->id, $site->id, $environment->id]) }}">@copy('pages.customer-portals.domain-manage')</a></td>@endif</tr>
        @empty <tr><td colspan="{{ $membership->role === 'owner' ? 4 : 3 }}">@copy('pages.customer-portals.no-environments')</td></tr> @endforelse
    </tbody></table></div>
    @if ($organization->allow_customer_ssh && in_array($membership->role, ['owner', 'site_admin'], true) && $development)
        <section class="card">
            <h2>@copy('pages.customer-portals.ssh-title')</h2>
            <p>@copy('pages.customer-portals.ssh-own-keys')</p>
            @if ($development->ssh_reconcile_pending)<p class="notice">{{ $development->ssh_reconcile_error }}</p>@endif
            @if ($sshStatus && $sshStatus['enabled'] && $sshHost && ! $development->ssh_reconcile_pending)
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
