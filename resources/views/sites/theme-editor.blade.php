@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('sites.theme-editor.title', ['site' => $site->title]))
@section('content')
    @php
        $parameters = $routeParameters + ['environment' => $environment->id];
        $customer = request()->routeIs('user.*');
        $canOpen = $environment->worker_claim_confirmed && ! $environment->worker_action_pending
            && ! $environment->worker_deletion_pending && $environment->displayStatus() === 'ready';
        $desktopConnected = $editor && $editor['desktop_available'] && ($editor['ssh']['enabled'] ?? false);
    @endphp
    <nav aria-label="@copy('sites.theme-editor.breadcrumb')"><a href="{{ $recordUrl }}">{{ $site->title }}</a> / <span aria-current="page">@copy('sites.theme-editor.edit-theme-2')</span></nav>
    <h1>@copy('sites.theme-editor.edit-your-development-theme') @include('aeris::guides.trigger', ['guide' => 'sites.theme-editor.overview', 'title' => \MM\Aeris\Support\Copy::text('sites.theme-editor.guide.overview.heading')])</h1>

    
    @include('aeris::components.notice-source', ['noticeSource' => 'theme-editor', 'modelMessages' => array_filter([
        $editorError,
        ! empty($editor['error']) ? ($customer ? \MM\Aeris\Support\Copy::text('sites.theme-editor.theme-editing-needs-attention-close-editing-below-then-try-again-or-cont') : $editor['error']) : null,
    ])])
    @if (! $editorError && $editor)
        @if (isset($editor['idle_timeout_seconds']))
            <div x-data="themeEditorIdle(@js(route($routePrefix.'.theme.status', $parameters)), @js(\Illuminate\Support\Arr::only($editor, ['state', 'idle_timeout_seconds', 'idle_warning_seconds', 'idle_expires_at'])), @js(config('aeris-copy.sites.theme-editor.runtime')))" x-effect="if (error) window.aerisNotify({source:'editor-status', message:error}); else window.aerisNotify({source:'editor-status', type:'clear'}); if (message) window.aerisNotify({source:'editor-idle', type:status.state === 'failed' ? 'error' : 'warning', message}); else window.aerisNotify({source:'editor-idle', type:'clear'})"></div>
        @endif
        @if (! $canOpen)<p class="notice">@copy('sites.theme-editor.start-the-development-environment-and-finish-any-pending-operations-befo')</p>@endif
        <section class="card">
            <h2>@copy('sites.theme-editor.edit-in-your-browser') @include('aeris::guides.trigger', ['guide' => 'sites.theme-editor.browser', 'title' => \MM\Aeris\Support\Copy::text('sites.theme-editor.guide.browser.heading')])</h2>

            @if ($editor['browser_available'])
                <form method="post" target="_blank" rel="noopener" action="{{ route($routePrefix.'.theme.browser', $parameters) }}">
                    @csrf
                    <button type="submit" @disabled(! $canOpen || $editor['state'] === 'failed')>@copy('sites.theme-editor.open-browser-editor')</button>
                </form>

            @else
                <p class="notice">{{ $customer ? \MM\Aeris\Support\Copy::text('sites.theme-editor.browser-editing-is-not-available-on-this-server-yet-contact-support-to-e') : ($editor['browser_unavailable_reason'] ?? \MM\Aeris\Support\Copy::text('sites.theme-editor.browser-editing-is-not-configured-on-this-worker')) }}</p>
            @endif
        </section>
        <section class="card" x-data="{connectionInstalled:false}">
            <h2>@copy('sites.theme-editor.edit-in-vs-code') @include('aeris::guides.trigger', ['guide' => 'sites.theme-editor.connection', 'title' => \MM\Aeris\Support\Copy::text('sites.theme-editor.guide.connection.heading')])</h2>

            @if ($editor['desktop_available'])
                <form method="post" enctype="multipart/form-data" action="{{ route($routePrefix.'.theme.desktop', $parameters) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                    @csrf
                    <label for="theme-public-key-file">@copy('sites.theme-editor.choose-your-public-key')</label>
                    <input id="theme-public-key-file" type="file" name="public_key_file" accept=".pub,text/plain">
                    <details><summary>@copy('sites.theme-editor.paste-a-public-key-instead')</summary><label>@copy('sites.theme-editor.public-key')<textarea name="public_key" rows="3" autocomplete="off"></textarea></label></details>
                    <button type="submit" :disabled="busy" @disabled(! $canOpen || $editor['state'] === 'failed') x-text="busy ? @js(\MM\Aeris\Support\Copy::text('sites.theme-editor.connecting')) : @js(\MM\Aeris\Support\Copy::text('sites.theme-editor.connect-this-computer'))">@copy('sites.theme-editor.connect-this-computer')</button>
                </form>
                <p class="notice">@copy('sites.theme-editor.only-your-public-key-is-sent-never-upload-or-paste-a-private-key')</p>
                @if ($desktopConnected)
                    <p><a href="{{ route($routePrefix.'.theme.connection', $parameters + ['kind' => 'config']) }}">@copy('sites.theme-editor.download-connection-settings')</a> · <a href="{{ route($routePrefix.'.theme.connection', $parameters + ['kind' => 'known-hosts']) }}">@copy('sites.theme-editor.download-trusted-server-key')</a></p>
                    <label><input type="checkbox" x-model="connectionInstalled"> @copy('sites.theme-editor.i-have-installed-the-connection-settings-and-trusted-server-key-on-this')</label>
                @endif
                @if ($desktopConnected)
                    <template x-if="connectionInstalled">
                        <p><a class="button" href="vscode://vscode-remote/ssh-remote+{{ $connectionAlias }}{{ $editor['theme_path'] }}">@copy('sites.theme-editor.open-theme-in-vs-code')</a></p>
                    </template>
                @endif
            @else
                <p class="notice">{{ $customer ? \MM\Aeris\Support\Copy::text('sites.theme-editor.desktop-editing-is-not-available-on-this-server-yet-contact-support-to-e') : ($editor['desktop_unavailable_reason'] ?? \MM\Aeris\Support\Copy::text('sites.theme-editor.desktop-editing-is-not-configured-on-this-worker')) }}</p>
            @endif
        </section>
        @if ($editor['state'] !== 'stopped')
            <section class="card">
                <p class="notice">@copy('sites.theme-editor.save-your-changes-before-closing-open-editors-will-be-disconnected')</p>
                <h2>@copy('sites.theme-editor.finished-editing') @include('aeris::guides.trigger', ['guide' => 'sites.theme-editor.closing', 'title' => \MM\Aeris\Support\Copy::text('sites.theme-editor.guide.closing.heading')])</h2>

                <form method="post" action="{{ route($routePrefix.'.theme.stop', $parameters) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                    @csrf @method('DELETE')
                    <button class="button-secondary" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('sites.theme-editor.closing')) : @js(\MM\Aeris\Support\Copy::text('sites.theme-editor.close-theme-editing'))">@copy('sites.theme-editor.close-theme-editing')</button>
                </form>
            </section>
        @endif
    @endif
    <p><a href="{{ $recordUrl }}#environment-{{ $environment->id }}">@copy('sites.theme-editor.back-to-value', ['value' => $site->title])</a></p>
@endsection
