@extends($layout ?? 'aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.sites.environments.ssh.title', ['site' => $site->title, 'environment' => $environmentLabel]))
@section('content')
    @php
        $parameters = $routeParameters + ['environment' => $environment->id];
        $sshOpen = $ssh && $ssh['enabled'] && ! $ssh['interrupted'];
        $sshInitial = $ssh ? ['state' => $sshOpen ? 'ready' : 'stopped'] + \Illuminate\Support\Arr::only($ssh, ['idle_timeout_seconds', 'idle_warning_seconds', 'idle_expires_at']) : null;
        $customer = $customerView ?? false;
    @endphp
    @include('aeris::sites.partials.breadcrumb', ['breadcrumbLabel' => \MM\Aeris\Support\Copy::text('pages.sites.environments.ssh.breadcrumb'), 'breadcrumbPage' => \MM\Aeris\Support\Copy::text('pages.sites.environments.ssh.open')])
    <h1>@copy('pages.sites.environments.ssh.heading', ['environment' => $environmentLabel]) @include('aeris::guides.trigger', ['guide' => 'applications.'.$site->application.'.editor.connection', 'title' => \MM\Aeris\Support\Copy::text('pages.guide-titles.site-environments.theme-editor.connection.heading')])</h1>

    @include('aeris::components.notice-source', ['noticeSource' => 'ssh', 'modelMessages' => array_filter([
        $sshError,
        ! $cloudflareEnabled ? \MM\Aeris\Support\Copy::text('pages.sites.environments.ssh.cloudflare-required') : null,
        $environment->ssh_reconcile_pending ? $environment->ssh_reconcile_error : null,
    ])])
    <section class="card theme-editor-card"
        @if ($sshInitial) x-data="themeEditorIdle(@js(route($routePrefix.'.ssh.status', $parameters)), @js($sshInitial), @js(config('aeris-copy.pages.sites.environments.ssh.runtime')))"
            x-effect="if (error) window.aerisNotify({source:'ssh-status',message:error}); else window.aerisNotify({source:'ssh-status',type:'clear'}); if(message) window.aerisNotify({source:'ssh-idle',message:message}); else window.aerisNotify({source:'ssh-idle',type:'clear'})"
        @endif>
        <p>@copy('pages.applications.'.$site->application.'.ssh.description')</p>
        @if ($customer)<p class="muted">@copy('pages.sites.environments.ssh.customer-description')</p>@endif
        @if ($ssh)
            <p @if ($sshInitial) x-text="status.state === 'ready' ? @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.ssh.enabled')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.ssh.disabled'))" @endif>
                @copy('pages.sites.environments.ssh.'.($sshOpen ? 'enabled' : 'disabled'))
            </p>
        @endif
        @if (! $canOpen)<p class="notice">@copy('pages.sites.environments.ssh.start-first')</p>@endif
        @if ($cloudflareEnabled && $ssh && $ssh['available'])
            <form method="post" enctype="multipart/form-data" action="{{ route($routePrefix.'.ssh.update', $parameters) }}"
                x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                @csrf @method('PUT')
                <div class="theme-editor-key-fields">
                    <div class="form-field">
                        <label for="environment-ssh-keys">@copy('pages.sites.environments.ssh.keys')</label>
                        <textarea id="environment-ssh-keys" name="public_keys" rows="4" autocomplete="off" autocapitalize="off" spellcheck="false" wrap="off" aria-describedby="environment-ssh-key-help">{{ implode("\n", $publicKeys) }}</textarea>
                    </div>
                    <div class="form-field">
                        <label for="environment-ssh-upload">@copy('pages.sites.environments.ssh.upload')</label>
                        <input id="environment-ssh-upload" type="file" name="public_key_files[]" accept=".pub,text/plain" multiple aria-describedby="environment-ssh-key-help">
                    </div>
                </div>
                <p id="environment-ssh-key-help" class="muted">@copy('pages.sites.environments.ssh.key-help')</p>
                <div class="form-actions">
                    <button type="submit" :disabled="busy" @disabled(! $canOpen)>
                        @copy('pages.sites.environments.ssh.'.($customer ? 'save-customer' : ($sshOpen ? 'update' : 'enable')))
                    </button>
                </div>
            </form>
        @elseif ($ssh && ! $ssh['available'])
            <p class="notice">{{ $ssh['unavailable_reason'] }}</p>
            <p class="muted">@copy('pages.sites.environments.ssh.'.($customer ? 'unavailable-customer-help' : 'unavailable-operator-help'))</p>
        @endif
        @if ($sshOpen && $sshHostname && $cloudflareEnabled)
            <div class="mt-5" x-show="status.state === 'ready'">
                <p><code>ssh -p {{ $ssh['port'] }} {{ $ssh['username'].'@'.$sshHostname }}</code></p>
                <p><code>cd {{ $ssh['path'] }}</code> (@copy($site->supports(\MM\Aeris\Applications\Capability::WORDPRESS_CLI) ? 'pages.sites.environments.ssh.wordpress-root' : 'pages.sites.environments.ssh.application-root'))</p>
                @if ($site->supports(\MM\Aeris\Applications\Capability::THEME_SEED))
                    <p><code>cd {{ $ssh['path'] }}/wp-content/themes/{{ $site->slug }}</code> (@copy('pages.sites.environments.ssh.theme-root'))</p>
                @endif
                <p>@copy('pages.sites.environments.ssh.idle')</p>
                <p class="muted">@copy('pages.sites.environments.ssh.public-dns')</p>
            </div>
        @endif
        @if ($sshOpen || $sshError)
            <div class="form-actions">
                <form method="post" action="{{ route($routePrefix.'.ssh.disable', $parameters) }}" x-data="{busy:false}"
                    x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                    @csrf @method('DELETE')
                    <button type="submit" class="button-secondary" :disabled="busy">@copy('pages.sites.environments.ssh.disable')</button>
                </form>
                @if ($sshOpen && $sshHostname && $cloudflareEnabled)
                    <a class="button-secondary" x-show="status.state === 'ready'" href="{{ route($routePrefix.'.ssh.connection', $parameters + ['kind' => 'config']) }}">@copy('pages.sites.environments.ssh.download-connection-settings')</a>
                    <a class="button-secondary" x-show="status.state === 'ready'" href="{{ route($routePrefix.'.ssh.connection', $parameters + ['kind' => 'known-hosts']) }}">@copy('pages.sites.environments.ssh.download-trusted-server-key')</a>
                @endif
            </div>
        @endif
    </section>
    <p><a href="{{ $recordUrl }}#environment-{{ $environment->id }}">@copy('pages.sites.environments.ssh.back-to-value', ['value' => $site->title])</a></p>
@endsection
