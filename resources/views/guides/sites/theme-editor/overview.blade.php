<p>@copy('sites.theme-editor.guide.overview.changes-you-save-appear-directly-in') <strong>{{ $site->title }} @copy('sites.theme-editor.guide.overview.development')</strong>@copy('sites.theme-editor.guide.overview.other-environments-are-not-changed')</p>
<p>@copy('sites.theme-editor.guide.overview.when-you-are-ready-to-share-your-changes-close-editing-here-and-use') <a href="{{ $recordUrl }}#environment-sync">@copy('sites.theme-editor.guide.overview.environment-sync')</a> @copy('sites.theme-editor.guide.overview.to-copy-the-theme-to-another-environment-close-editing-before-backups-or')</p>
@if (isset($editor['idle_timeout_seconds']))
    <h3>@copy('sites.theme-editor.automatic-closing')</h3>
    @include('aeris::guides.sites.theme-editor.automatic-closing')
@endif
