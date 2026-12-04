<section class="card" aria-labelledby="setup-intro-heading">
    <h2 id="setup-intro-heading">@copy('management.setup-introduction.welcome-to-your-portal') @include('aeris::guides.trigger', ['guide' => 'management.setup-introduction.welcome-to-your-portal', 'title' => \MM\Aeris\Support\Copy::text('management.setup-introduction.welcome-to-your-portal')])</h2>

    <a class="button" href="{{ route('management.setup') }}">@copy('management.setup-introduction.start-setup')</a>
    <form method="post" action="{{ route('management.setup.finish') }}">
        @csrf
        <button class="button button-secondary" type="submit">@copy('management.setup-introduction.skip-setup-for-now')</button>
    </form>

</section>
