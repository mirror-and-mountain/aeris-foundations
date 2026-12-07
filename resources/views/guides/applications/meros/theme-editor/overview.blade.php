<p>@copy('guides.site-environments.theme-editor.overview.changes-you-save-appear-directly-in') <strong>{{ $site->title }} @copy('guides.site-environments.theme-editor.overview.development')</strong>@copy('guides.site-environments.theme-editor.overview.other-environments-are-not-changed')</p>
<p>@copy('guides.site-environments.theme-editor.overview.when-you-are-ready-to-share-your-changes-close-editing-here-and-use') <a href="{{ $recordUrl }}#environment-sync">@copy('guides.site-environments.theme-editor.overview.environment-sync')</a> @copy('guides.site-environments.theme-editor.overview.to-copy-the-theme-to-another-environment-close-editing-before-backups-or')</p>
@if (isset($editor['idle_timeout_seconds']))
    <h3>@copy('pages.sites.environments.theme-editor.automatic-closing')</h3>
    @include('aeris::guides.applications.meros.theme-editor.automatic-closing')
@endif
