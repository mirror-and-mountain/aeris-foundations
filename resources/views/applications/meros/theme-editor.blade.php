@extends($layout ?? 'aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.title', ['site' => $site->title]))
@section('content')
    @php
        $parameters = $routeParameters + ['environment' => $environment->id];
        $canOpen = $environment->worker_claim_confirmed && ! $environment->worker_action_pending
            && ! $environment->worker_deletion_pending && $environment->displayStatus() === 'ready';
        $sshOpen = $ssh && $ssh['enabled'] && ! $ssh['interrupted'];
        $sshInitial = $ssh ? ['state' => $sshOpen ? 'ready' : 'stopped'] + \Illuminate\Support\Arr::only($ssh, ['idle_timeout_seconds', 'idle_warning_seconds', 'idle_expires_at']) : null;
    @endphp
    <nav aria-label="@copy('pages.sites.environments.theme-editor.breadcrumb')"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <span aria-current="page">@copy('pages.sites.environments.theme-editor.edit-theme-2')</span></nav>
    <h1>@copy('pages.sites.environments.theme-editor.edit-your-development-theme') @include('aeris::guides.trigger', ['guide' => 'applications.meros.theme-editor.overview', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.theme-editor.overview.heading')])</h1>

    @include('aeris::components.notice-source', ['noticeSource' => 'theme-editor', 'modelMessages' => array_filter([
        $editorError,
        ($customerView ?? false) ? null : $sshError,
        ! $cloudflareEnabled ? \MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.cloudflare-required') : null,
        ! empty($editor['error']) ? $editor['error'] : null,
    ])])
    @if (! $editorError && $editor)
        @if (isset($editor['idle_timeout_seconds']))
            <div x-data="themeEditorIdle(@js(route($routePrefix.'.theme.status', $parameters)), @js(\Illuminate\Support\Arr::only($editor, ['state', 'idle_timeout_seconds', 'idle_warning_seconds', 'idle_expires_at'])), @js(config('aeris-copy.pages.sites.environments.theme-editor.runtime')))" x-effect="if (error) window.aerisNotify({source:'editor-status', message:error}); else window.aerisNotify({source:'editor-status', type:'clear'}); if (message) window.aerisNotify({source:'editor-idle', type:status.state === 'failed' ? 'error' : 'warning', message}); else window.aerisNotify({source:'editor-idle', type:'clear'})"></div>
        @endif
        @if (! $canOpen)<p class="notice">@copy('pages.sites.environments.theme-editor.start-the-development-environment-and-finish-any-pending-operations-befo')</p>@endif
        <section class="card theme-editor-card">
            <div class="card-header">
                <h2>@copy('pages.sites.environments.theme-editor.edit-in-your-browser') @include('aeris::guides.trigger', ['guide' => 'applications.meros.theme-editor.browser', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.theme-editor.browser.heading')])</h2>
                @if ($cloudflareEnabled && $editor['browser_available'])
                    <form class="form-actions" method="post" target="_blank" rel="noopener" action="{{ route($routePrefix.'.theme.browser', $parameters) }}">
                        @csrf
                        <button type="submit" @disabled(! $canOpen || $editor['state'] === 'failed')>@copy('pages.sites.environments.theme-editor.open-browser-editor')</button>
                    </form>
                @endif
            </div>
            @if (! $editor['browser_available'])
                <p class="notice">{{ $editor['browser_unavailable_reason'] ?? \MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.browser-editing-is-not-configured-on-this-worker') }}</p>
            @endif
        </section>
    @endif
        @if ($editorError || ($editor && $editor['state'] !== 'stopped') || $browserRouteConfigured)
            <section class="card theme-editor-card">
                <div class="card-header">
                    <h2>@copy('pages.sites.environments.theme-editor.finished-editing') @include('aeris::guides.trigger', ['guide' => 'applications.meros.theme-editor.closing', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.theme-editor.closing.heading')])</h2>
                    <form class="form-actions" method="post" action="{{ route($routePrefix.'.theme.stop', $parameters) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                        @csrf @method('DELETE')
                        <button class="button-secondary" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.closing')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.close-theme-editing'))">@copy('pages.sites.environments.theme-editor.close-theme-editing')</button>
                    </form>
                </div>
                <p class="notice">@copy('pages.sites.environments.theme-editor.save-your-changes-before-closing-open-editors-will-be-disconnected')</p>
            </section>
        @endif
        @unless ($customerView ?? false)
        <section class="card theme-editor-card"
            @if ($sshInitial) x-data="themeEditorIdle(@js(route($routePrefix.'.ssh.status', $parameters)), @js($sshInitial), @js(config('aeris-copy.pages.sites.environments.theme-editor.ssh-runtime')))"
                x-effect="if (error) window.aerisNotify({source:'ssh-status',message:error}); else window.aerisNotify({source:'ssh-status',type:'clear'}); if(message) window.aerisNotify({source:'ssh-idle',message:message}); else window.aerisNotify({source:'ssh-idle',type:'clear'})"
            @endif>
            <div class="card-header"><h2>@copy('pages.sites.environments.theme-editor.ssh-title') @include('aeris::guides.trigger', ['guide' => 'applications.meros.theme-editor.connection', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.theme-editor.connection.heading')])</h2></div>
            <p>@copy('pages.sites.environments.theme-editor.ssh-description')</p>
            @if ($environment->ssh_reconcile_pending)<p class="notice">{{ $environment->ssh_reconcile_error }}</p>@endif
            @if ($ssh)
                <p @if ($sshInitial) x-text="status.state === 'ready' ? @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.ssh-enabled')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.ssh-disabled'))" @endif>
                    @copy('pages.sites.environments.theme-editor.'.($sshOpen ? 'ssh-enabled' : 'ssh-disabled'))
                </p>
            @endif
            @if ($cloudflareEnabled && $ssh && $ssh['available'])
                <form method="post" enctype="multipart/form-data" action="{{ route($routePrefix.'.ssh.update', $parameters) }}"
                    x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                    @csrf @method('PUT')
                    <div class="theme-editor-key-fields">
                        <div class="form-field">
                            <label for="development-ssh-keys">@copy('pages.sites.environments.theme-editor.ssh-keys')</label>
                            <textarea id="development-ssh-keys" name="public_keys" rows="4" autocomplete="off" autocapitalize="off" spellcheck="false" wrap="off" aria-describedby="development-ssh-key-help">{{ implode("\n", $environment->ssh_public_keys ?? []) }}</textarea>
                        </div>
                        <div class="form-field">
                            <label for="development-ssh-upload">@copy('pages.sites.environments.theme-editor.ssh-upload')</label>
                            <input id="development-ssh-upload" type="file" name="public_key_files[]" accept=".pub,text/plain" multiple aria-describedby="development-ssh-key-help">
                        </div>
                    </div>
                    <p id="development-ssh-key-help" class="muted">@copy('pages.sites.environments.theme-editor.only-your-public-key-is-sent-never-upload-or-paste-a-private-key')</p>
                    <div class="form-actions">
                        <button type="submit" :disabled="busy" @disabled(! $canOpen)
                            x-text="status.state === 'ready' ? @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.ssh-update')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.ssh-enable'))">
                            @copy('pages.sites.environments.theme-editor.'.($sshOpen ? 'ssh-update' : 'ssh-enable'))
                        </button>
                    </div>
                </form>
            @elseif ($ssh && ! $ssh['available'])
                <p class="notice">{{ $ssh['unavailable_reason'] }}</p>
            @endif
            @if ($sshOpen || $sshError)
                <form class="form-actions" method="post" action="{{ route($routePrefix.'.ssh.disable', $parameters) }}" x-data="{busy:false}"
                    x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                    @csrf @method('DELETE')
                    <button type="submit" class="button-secondary" :disabled="busy">@copy('pages.sites.environments.theme-editor.ssh-disable')</button>
                </form>
            @endif
            @if ($sshOpen && $sshHostname && $cloudflareEnabled)
                <div x-show="status.state === 'ready'">
                <p><code>ssh -p {{ $ssh['port'] }} {{ $ssh['username'].'@'.$sshHostname }}</code></p>
                <p><code>{{ $ssh['path'] }}</code></p>
                <p>@copy('pages.sites.environments.theme-editor.ssh-idle')</p>
                <p class="muted">@copy('pages.sites.environments.theme-editor.ssh-public-dns')</p>
                <div class="form-actions">
                    <a class="button-secondary" href="{{ route($routePrefix.'.ssh.connection', $parameters + ['kind' => 'config']) }}">@copy('pages.sites.environments.theme-editor.download-connection-settings')</a>
                    <a class="button-secondary" href="{{ route($routePrefix.'.ssh.connection', $parameters + ['kind' => 'known-hosts']) }}">@copy('pages.sites.environments.theme-editor.download-trusted-server-key')</a>
                </div>
                </div>
            @endif
        </section>
        @endunless
    <p><a href="{{ $recordUrl }}#environment-{{ $environment->id }}">@copy('pages.sites.environments.theme-editor.back-to-value', ['value' => $site->title])</a></p>
@endsection
