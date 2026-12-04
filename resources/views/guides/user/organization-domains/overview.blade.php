<p>@copy('user.organization-domains.guide.overview-connect')</p>
<p>@copy('user.organization-domains.guide.overview-verify')</p>
<p>@copy('user.organization-domains.guide.choose-environment')</p>
<p>@copy('user.organization-domains.guide.dns-names')</p>
<p>@copy('user.organization-domains.guide.dns-routing')</p>
<p>@copy('user.organization-domains.guide.dns-validation')</p>
<p>@copy('user.organization-domains.guide.wordpress-address')</p>
<p>@copy('user.organization-domains.guide.domain-removal')</p>
@if ($automaticDomains)
    <p>@copy('user.organization-domains.guide.for-example') <code>@copy('user.organization-domains.guide.www-example-com')</code>@copy('user.organization-domains.guide.enter-just-the-domain-name-without-https')</p>
@else
    <p>@copy('user.organization-domains.guide.unavailable')</p>
@endif
