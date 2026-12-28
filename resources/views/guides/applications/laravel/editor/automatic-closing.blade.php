{!! app(\MM\Aeris\Support\GuideMarkdown::class)->render('applications.laravel.editor.automatic-closing', ['idle_minutes' => (int) ceil($editor['idle_timeout_seconds'] / 60)]) !!}
