@extends($layout ?? 'aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.applications.'.$site->application.'.editor.title', ['site' => $site->title]))
@section('content')
    @php
        $parameters = $routeParameters + ['environment' => $environment->id];
        $canOpen = $environment->worker_claim_confirmed && ! $environment->worker_action_pending
            && ! $environment->worker_deletion_pending && $environment->displayStatus() === 'ready';
    @endphp
    @include('aeris::sites.partials.breadcrumb', ['breadcrumbLabel' => \MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.breadcrumb'), 'breadcrumbPage' => \MM\Aeris\Support\Copy::text('pages.applications.'.$site->application.'.editor.breadcrumb')])
    <h1>@copy('pages.applications.'.$site->application.'.editor.heading') @include('aeris::guides.trigger', ['guide' => 'applications.'.$site->application.'.editor.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.guide-titles.site-environments.theme-editor.overview.heading')])</h1>

    @include('aeris::components.notice-source', ['noticeSource' => 'theme-editor', 'modelMessages' => array_filter([
        $editorError,
        ! $cloudflareEnabled ? \MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.cloudflare-required') : null,
        ! empty($editor['error']) ? $editor['error'] : null,
    ])])
    @if (! $editorError && $editor)
        @if (isset($editor['idle_timeout_seconds']))
            <div x-data="themeEditorIdle(@js(route($routePrefix.'.theme.status', $parameters)), @js(\Illuminate\Support\Arr::only($editor, ['state', 'idle_timeout_seconds', 'idle_warning_seconds', 'idle_expires_at'])), @js(config('aeris-copy.pages.sites.environments.theme-editor.runtime')))" x-effect="if (error) window.aerisNotify({source:'editor-status', message:error}); else window.aerisNotify({source:'editor-status', type:'clear'}); if (message) window.aerisNotify({source:'editor-idle', type:status.state === 'failed' ? 'error' : 'warning', message}); else window.aerisNotify({source:'editor-idle', type:'clear'})"></div>
        @endif
        @if (! $canOpen)<p class="notice">@copy('pages.applications.'.$site->application.'.editor.start-first')</p>@endif
        <section class="card theme-editor-card">
            <div class="card-header">
                <h2>@copy('pages.sites.environments.theme-editor.edit-in-your-browser') @include('aeris::guides.trigger', ['guide' => 'applications.'.$site->application.'.editor.browser', 'title' => \MM\Aeris\Support\Copy::text('pages.guide-titles.site-environments.theme-editor.browser.heading')])</h2>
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
                    <h2>@copy('pages.sites.environments.theme-editor.finished-editing') @include('aeris::guides.trigger', ['guide' => 'applications.'.$site->application.'.editor.closing', 'title' => \MM\Aeris\Support\Copy::text('pages.guide-titles.site-environments.theme-editor.closing.heading')])</h2>
                    <form class="form-actions" method="post" action="{{ route($routePrefix.'.theme.stop', $parameters) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                        @csrf @method('DELETE')
                        <button class="button-secondary" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.closing')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor.close-theme-editing'))">@copy('pages.sites.environments.theme-editor.close-theme-editing')</button>
                    </form>
                </div>
                <p class="notice">@copy('pages.sites.environments.theme-editor.save-your-changes-before-closing-open-editors-will-be-disconnected')</p>
            </section>
        @endif
        @if ($sshAllowed)
            <p><a href="{{ route($routePrefix.'.ssh.show', $parameters) }}">@copy('pages.applications.'.$site->application.'.editor.ssh-link')</a></p>
        @endif
    <p><a href="{{ $recordUrl }}#environment-{{ $environment->id }}">@copy('pages.sites.environments.theme-editor.back-to-value', ['value' => $site->title])</a></p>
@endsection
