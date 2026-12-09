@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.title', ['site' => $site->title]))
@section('content')
    @php
        $parameters = $routeParameters + ['environment' => $environment->id];
        $canOpen = $environment->worker_claim_confirmed && ! $environment->worker_action_pending
            && ! $environment->worker_deletion_pending && $environment->displayStatus() === 'ready';
        $desktopConnected = $editor && $editor['desktop_available'] && ($editor['ssh']['enabled'] ?? false);
    @endphp
    <nav aria-label="@copy('pages.sites.environments.theme-editor.breadcrumb')"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <span aria-current="page">@copy('pages.sites.environments.theme-editor.edit-theme-2')</span></nav>
    <h1>@copy('pages.sites.environments.theme-editor.edit-your-development-theme') @include('aeris::guides.trigger', ['guide' => 'applications.meros.theme-editor.overview', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.theme-editor.overview.heading')])</h1>

    @include('aeris::components.notice-source', ['noticeSource' => 'theme-editor', 'modelMessages' => array_filter([
        $editorError,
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
                @if ($editor['browser_available'])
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
        <section class="card theme-editor-card" x-data="{connectionInstalled:false}">
            <div class="card-header">
                <h2>@copy('pages.sites.environments.theme-editor.edit-in-vs-code') @include('aeris::guides.trigger', ['guide' => 'applications.meros.theme-editor.connection', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.theme-editor.connection.heading')])</h2>
            </div>

            @if ($editor['desktop_available'])
                <form method="post" enctype="multipart/form-data" action="{{ route($routePrefix.'.theme.desktop', $parameters) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                    @csrf
                    <div class="theme-editor-key-fields">
                        <label for="theme-public-key-file">@copy('pages.sites.environments.theme-editor.choose-your-public-key')</label>
                        <input id="theme-public-key-file" type="file" name="public_key_file" accept=".pub,text/plain">
                        <details><summary>@copy('pages.sites.environments.theme-editor.paste-a-public-key-instead')</summary><label>@copy('pages.sites.environments.theme-editor.public-key')<textarea name="public_key" rows="3" autocomplete="off"></textarea></label></details>
                    </div>
                    <p class="notice">@copy('pages.sites.environments.theme-editor.only-your-public-key-is-sent-never-upload-or-paste-a-private-key')</p>
                    <div class="card-footer form-actions">
                        <button type="submit" :disabled="busy" @disabled(! $canOpen || $editor['state'] === 'failed') x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.connecting')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.connect-this-computer'))">@copy('pages.sites.environments.theme-editor.connect-this-computer')</button>
                    </div>
                </form>
                @if ($desktopConnected)
                    <div class="form-actions">
                        <a class="button-secondary" href="{{ route($routePrefix.'.theme.connection', $parameters + ['kind' => 'config']) }}">@copy('pages.sites.environments.theme-editor.download-connection-settings')</a>
                        <a class="button-secondary" href="{{ route($routePrefix.'.theme.connection', $parameters + ['kind' => 'known-hosts']) }}">@copy('pages.sites.environments.theme-editor.download-trusted-server-key')</a>
                    </div>
                    <label class="checkbox-label"><input type="checkbox" x-model="connectionInstalled"> @copy('pages.sites.environments.theme-editor.i-have-installed-the-connection-settings-and-trusted-server-key-on-this')</label>
                    <template x-if="connectionInstalled">
                        <div class="form-actions theme-editor-launch"><a class="button" href="vscode://vscode-remote/ssh-remote+{{ $connectionAlias }}{{ $editor['theme_path'] }}">@copy('pages.sites.environments.theme-editor.open-theme-in-vs-code')</a></div>
                    </template>
                @endif
            @else
                <p class="notice">{{ $editor['desktop_unavailable_reason'] ?? \MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.desktop-editing-is-not-configured-on-this-worker') }}</p>
            @endif
        </section>
        @if ($editor['state'] !== 'stopped')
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
    @endif
    <p><a href="{{ $recordUrl }}#environment-{{ $environment->id }}">@copy('pages.sites.environments.theme-editor.back-to-value', ['value' => $site->title])</a></p>
@endsection
