{!! app(\MM\Aeris\Support\GuideMarkdown::class)->render('workers.form.connection', [], ['existing_worker' => $worker->exists, 'new_worker' => ! $worker->exists]) !!}
