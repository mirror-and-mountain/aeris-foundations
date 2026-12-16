{!! app(\MM\Aeris\Support\GuideMarkdown::class)->render('organizations.domains.overview', [], ['automatic_domains' => $automaticDomains, 'manual_domains' => ! $automaticDomains]) !!}
