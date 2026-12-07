<section class="card" aria-labelledby="setup-intro-heading">
    <h2 id="setup-intro-heading">@copy('pages.setup.introduction.welcome-to-your-portal') @include('aeris::guides.trigger', ['guide' => 'setup.introduction.welcome-to-your-portal', 'title' => \MM\Aeris\Support\Copy::text('pages.setup.introduction.welcome-to-your-portal')])</h2>

    <a class="button" href="{{ route('management.setup') }}">@copy('pages.setup.introduction.start-setup')</a>
    <form method="post" action="{{ route('management.setup.finish') }}">
        @csrf
        <button class="button button-secondary" type="submit">@copy('pages.setup.introduction.skip-setup-for-now')</button>
    </form>

</section>
