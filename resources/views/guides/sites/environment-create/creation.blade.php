<p>@copy('sites.environment-create.guide.creation.add-a-separate-environment-for-value-it-will-run-on-the-same-worker-as-t', ['value' => $site->title])</p>
<p>@copy('sites.environment-create.guide.creation.the-theme-is-copied-from-value-without-git-history-or-secrets-wordpress', ['value' => $root?->name])</p>
<small>@copy('sites.environment-create.guide.creation.custom-domains-need-their-dns-connection-set-up-separately')</small>
