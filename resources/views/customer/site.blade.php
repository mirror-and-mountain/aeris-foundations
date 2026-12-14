@extends('aeris::layouts.customer')
@section('title', $site->title)
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> / {{ $site->title }}</nav>
    <h1>{{ $site->title }}</h1>
    @if ($issues->isNotEmpty())
        <section class="card site-issues" aria-labelledby="site-issues-heading">
            <h2 id="site-issues-heading">@copy('pages.shared.issues.heading')</h2>
            <div class="table-scroll">
                <table class="data-table site-issue-table">
                    <thead><tr><th scope="col">@copy('pages.shared.issues.columns.environment')</th><th scope="col">@copy('pages.shared.issues.columns.problem')</th><th scope="col">@copy('pages.shared.issues.columns.actions')</th></tr></thead>
                    <tbody>
                    @foreach ($issues as $issue)
                        <tr class="site-issue" data-issue="{{ $issue['key'] }}">
                            <td><span class="status status-failed site-issue-scope">{{ $issue['scope'] }}</span></td>
                            <td class="site-issue-body"><strong class="site-issue-title">{{ $issue['title'] }}</strong><p class="site-issue-reason">{{ $issue['reason'] }}</p></td>
                            <td>
                                @if ($issue['environment'] && in_array($membership->role, ['owner', 'site_admin'], true))
                                    <div class="action-bar" x-data="{ busy: false }">
                                        @if ($issue['retry'])
                                            <form method="post" action="{{ route('customer.sites.environments.retry', [$organization->id, $site->id, $issue['environment']->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                                @csrf<button type="submit" class="icon-action" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.retry') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.retry') }}" :disabled="busy"><svg class="action-icon" aria-hidden="true"><use href="#icon-restore"></use></svg></button>
                                            </form>
                                        @endif
                                        @if ($issue['action'] === 'check')
                                            <form method="post" action="{{ route('customer.sites.environments.check', [$organization->id, $site->id, $issue['environment']->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                                @csrf<button type="submit" class="icon-action" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.check-customer') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.check-customer') }}" :disabled="busy"><svg class="action-icon" aria-hidden="true"><use href="#icon-refresh"></use></svg></button>
                                            </form>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
    <div class="card table-scroll"><table><thead><tr><th scope="col">@copy('pages.customer-portals.environment')</th><th scope="col">@copy('pages.customer-portals.status')</th><th scope="col">@copy('pages.customer-portals.address')</th>@if ($membership->role === 'owner')<th scope="col">@copy('pages.customer-portals.billing-actions')</th>@endif</tr></thead><tbody>
        @forelse ($site->environments as $environment)
            <tr><td>{{ ucfirst($environment->name) }}</td><td>{{ $environment->status }}</td><td>@if ($environment->url)<a href="{{ $environment->url }}" rel="noopener noreferrer">{{ $environment->url }}</a>@else — @endif</td>@if ($membership->role === 'owner')<td><a href="{{ route('customer.environment-domain.show', [$organization->id, $site->id, $environment->id]) }}">@copy('pages.customer-portals.domain-manage')</a></td>@endif</tr>
        @empty <tr><td colspan="{{ $membership->role === 'owner' ? 4 : 3 }}">@copy('pages.customer-portals.no-environments')</td></tr> @endforelse
    </tbody></table></div>
    @if ($organization->allow_customer_ssh && in_array($membership->role, ['owner', 'site_admin'], true) && $development)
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
