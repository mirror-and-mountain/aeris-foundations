<p>@copy('guides.organizations.domains.overview-connect')</p>
<p>@copy('guides.organizations.domains.overview-verify')</p>
<p>@copy('guides.organizations.domains.choose-environment')</p>
<p>@copy('guides.organizations.domains.dns-names')</p>
<p>@copy('guides.organizations.domains.dns-routing')</p>
<p>@copy('guides.organizations.domains.dns-validation')</p>
<p>@copy('guides.organizations.domains.wordpress-address')</p>
<p>@copy('guides.organizations.domains.domain-removal')</p>
@if ($automaticDomains)
    <p>@copy('guides.organizations.domains.for-example') <code>@copy('guides.organizations.domains.www-example-com')</code>@copy('guides.organizations.domains.enter-just-the-domain-name-without-https')</p>
@else
    <p>@copy('guides.organizations.domains.unavailable')</p>
@endif
