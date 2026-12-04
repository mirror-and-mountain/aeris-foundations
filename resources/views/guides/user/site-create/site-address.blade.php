@if ($automaticDomains)
    <p>@copy('user.site-create.guide.we-ll-set-up-a-site-address')</p>
@else
    <p>@copy('user.site-create.guide.the-site-will-use-a-worker-local')</p>
@endif
