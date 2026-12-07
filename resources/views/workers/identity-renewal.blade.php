<article class="card">
    <h2>@copy('pages.workers.show.identity.title')</h2>
    <p>@copy('pages.workers.show.identity.description')</p>
    @if ($pending = $worker->pending_tls_renewal)
        <p role="status">@copy('pages.workers.show.identity.paused')</p>
        <ol>
            <li>@copy('pages.workers.show.identity.download-instructions')</li>
            <li>@copy('pages.workers.show.identity.apply-instructions')
                <pre><code>chmod 600 aeris-worker-identity-{{ $worker->id }}.json
aeris stop
aeris renew-identity --bundle aeris-worker-identity-{{ $worker->id }}.json --sha256 {{ $pending['sha256'] }}
aeris run</code></pre>
            </li>
            <li>@copy('pages.workers.show.identity.activate-instructions')</li>
        </ol>
        <p>@copy('pages.workers.show.identity.foreground')</p>
        <p>@copy('pages.workers.show.identity.rollback')</p>
        @if ($pending['bundle'] !== null && now()->lt($pending['download_expires_at']))
            <form method="post" action="{{ route('workers.identity.download', $worker) }}">
                @csrf
                <input type="hidden" name="renewal_id" value="{{ $pending['id'] }}">
                <button type="submit">@copy('pages.workers.show.identity.download')</button>
            </form>
        @endif
        <form method="post" action="{{ route('workers.identity.reissue', $worker) }}">
            @csrf
            <input type="hidden" name="renewal_id" value="{{ $pending['id'] }}">
            <button type="submit" class="button-secondary">@copy('pages.workers.show.identity.reissue')</button>
        </form>
        @if ($pending['downloaded_at'] !== null)
            <form method="post" action="{{ route('workers.identity.activate', $worker) }}">
                @csrf
                <input type="hidden" name="renewal_id" value="{{ $pending['id'] }}">
                <button type="submit">@copy('pages.workers.show.identity.activate')</button>
            </form>
        @endif
        <form method="post" action="{{ route('workers.identity.destroy', $worker) }}">
            @csrf @method('DELETE')
            <input type="hidden" name="renewal_id" value="{{ $pending['id'] }}">
            <button type="submit" class="button-secondary">@copy('pages.workers.show.identity.cancel')</button>
        </form>
    @else
        <form method="post" action="{{ route('workers.identity.store', $worker) }}">
            @csrf
            <label for="renew-worker-confirmation">@copy('pages.workers.show.identity.confirm') {{ $worker->name }}</label>
            <input id="renew-worker-confirmation" name="confirmation" required autocomplete="off">
            <button type="submit">@copy('pages.workers.show.identity.prepare')</button>
        </form>
    @endif
</article>
