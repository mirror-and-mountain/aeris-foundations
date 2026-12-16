{!! app(\MM\Aeris\Support\GuideMarkdown::class)->render('applications.meros.theme-editor.overview', ['site_title' => $site->title, 'sync_url' => $recordUrl.'#environment-sync']) !!}
@if (isset($editor['idle_timeout_seconds']))
    <h3>@copy('pages.sites.environments.theme-editor.automatic-closing')</h3>
    @include('aeris::guides.applications.meros.theme-editor.automatic-closing')
@endif
