{!! app(\MM\Aeris\Support\GuideMarkdown::class)->render('applications.meros.theme-editor.automatic-closing', ['idle_minutes' => (int) ceil($editor['idle_timeout_seconds'] / 60)]) !!}
