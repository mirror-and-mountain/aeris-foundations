<section class="card" aria-labelledby="setup-intro-heading">
    <h2 id="setup-intro-heading">Welcome to your portal</h2>
    <p>Connect a worker to run sites, then choose whether to use Cloudflare for public addresses. The setup guide walks you through both.</p>
    <a class="button" href="{{ route('management.setup') }}">Start setup</a>
    <form method="post" action="{{ route('management.setup.finish') }}">
        @csrf
        <button class="button button-secondary" type="submit">Skip setup for now</button>
    </form>
    <p class="muted">Without Cloudflare, sites use worker-local addresses by default. You'll still need a connected worker to create sites.</p>
</section>
