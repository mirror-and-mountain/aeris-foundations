@unless ($organization)
    @include('aeris::guides.user.organization-settings.create')
@endunless
<p>@copy('user.organization-settings.guide.a-unique-identifier-for-your-organization-use')</p>
