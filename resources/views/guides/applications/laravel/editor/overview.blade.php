{!! app(\MM\Aeris\Support\GuideMarkdown::class)->render('applications.laravel.editor.overview', ['site_title' => $site->title]) !!}
@if (isset($editor['idle_timeout_seconds']))
    <h3>@copy('pages.sites.environments.theme-editor.automatic-closing')</h3>
    @include('aeris::guides.applications.laravel.editor.automatic-closing')
@endif
