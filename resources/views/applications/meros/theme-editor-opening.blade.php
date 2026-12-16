@extends($layout ?? 'aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor-opening.opening-your-theme'))
@section('content')
    @php($parameters = $routeParameters + ['environment' => $environment->id])
    @include('aeris::sites.partials.breadcrumb', ['breadcrumbLabel' => \MM\Aeris\Support\Copy::text('pages.organizations.show.breadcrumb'), 'breadcrumbPage' => \MM\Aeris\Support\Copy::text('pages.sites.environments.theme-editor-opening.opening-your-theme')])
    <h1>@copy('pages.sites.environments.theme-editor-opening.opening-your-theme')</h1>
    @if ($handoff)
        <div x-data x-init="$nextTick(() => $refs.editor.submit())">
            <p role="status">@copy('pages.sites.environments.theme-editor-opening.your-theme-is-ready-taking-you-to-the-editor')</p>
            <form method="post" action="{{ $handoff['url'] }}" x-ref="editor">
                <input type="hidden" name="ticket" value="{{ $handoff['ticket'] }}">
                <button type="submit">@copy('pages.sites.environments.theme-editor-opening.continue-to-editor')</button>
            </form>
        </div>
    @else
        <div x-data="themeEditorOpening(@js(route($routePrefix.'.theme.status', $parameters)), @js(config('aeris-copy.pages.sites.environments.theme-editor-opening.runtime')))" x-effect="if (error) window.aerisNotify({source:'editor-opening', message:error})">
            <section class="card" x-show="!error"><p role="status">@copy('pages.sites.environments.theme-editor-opening.getting-your-theme-ready-the-first-launch-may-take-a-few-minutes-please')</p><div class="progress-track" role="progressbar" aria-label="@copy('pages.sites.environments.theme-editor-opening.opening-your-theme')"></div></section>
            <form method="post" action="{{ route($routePrefix.'.theme.browser', $parameters) }}" x-ref="continue">
                @csrf
                <noscript><p>@copy('pages.sites.environments.theme-editor-opening.reload-the-editing-page-to-check-whether-preparation-is-complete-then-tr')</p></noscript>
            </form>
        </div>
    @endif
    <p><a href="{{ route($routePrefix.'.theme.edit', $parameters) }}">@copy('pages.sites.environments.theme-editor-opening.back-to-theme-editing')</a></p>
@endsection
