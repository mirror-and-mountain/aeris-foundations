<p>@copy('workers.form.guides.connection.p-workers-require-https-in-hosted-mode-their')</p>
<p>@copy('workers.form.guides.connection.p-the-server-label-is-supplied-by-the')</p>
<p>@copy('workers.form.guides.connection.p-tags-are-comma-separated-labels-such-as')</p>
<p>@if ($worker->exists) @copy('workers.form.guides.connection.p-leave-the-token-blank-to-keep-it') @else @copy('workers.form.guides.connection.p-the-api-token-must-contain-at-least') @endif</p>
