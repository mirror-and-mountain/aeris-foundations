{!! app(\MM\Aeris\Support\GuideMarkdown::class)->render('organizations.site-create.site-address', [], ['automatic_domains' => $automaticDomains, 'manual_domains' => ! $automaticDomains]) !!}
