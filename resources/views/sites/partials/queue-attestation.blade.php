@php
    $queueConsumers = app(\MM\Aeris\Portal\Services\QueueWorkerHealth::class)->consumers();
@endphp
<x-aeris::modal class="dialog-md" x-ref="attest" aria-labelledby="queue-attest-heading" x-init="$nextTick(() => $el.showModal())" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.attest.close()">
    <div class="dialog-header"><h3 id="queue-attest-heading">@copy('pages.shared.issues.emergency.attest-title')</h3></div>
    <p>{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.emergency.unproven', ['count' => (int) session('emergency_unproven')]) }}</p>
    <h4>@copy('pages.shared.issues.queue.heading')</h4>
    @if ($queueConsumers->isEmpty())
        <p class="muted">@copy('pages.shared.issues.queue.none')</p>
    @else
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th scope="col">@copy('pages.shared.issues.queue.columns.process')</th><th scope="col">@copy('pages.shared.issues.queue.columns.queues')</th><th scope="col">@copy('pages.shared.issues.queue.columns.state')</th><th scope="col">@copy('pages.shared.issues.queue.columns.seen')</th></tr></thead>
                <tbody>
                @foreach ($queueConsumers as $consumer)
                    @php
                        $consumerState = $consumer->stopped ? 'stopped' : ($consumer->busy ? 'busy' : (\Carbon\CarbonImmutable::parse($consumer->last_seen_at)->lt(now()->subMinutes(2)) ? 'silent' : 'idle'));
                    @endphp
                    <tr>
                        <td>{{ $consumer->pid }}</td>
                        <td>{{ $consumer->queues }}</td>
                        <td>{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.queue.states.'.$consumerState) }}</td>
                        <td><time datetime="{{ \Carbon\CarbonImmutable::parse($consumer->last_seen_at)->toIso8601String() }}">{{ \Carbon\CarbonImmutable::parse($consumer->last_seen_at)->timezone(config('app.timezone'))->format('M j, g:i:s A') }}</time></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <p class="muted">@copy('pages.shared.issues.queue.restart-body')</p>
    <form method="post" action="{{ route('queue-workers.restart') }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
        @csrf<button type="submit" class="button-secondary" :disabled="busy">@copy('pages.shared.issues.queue.restart')</button>
    </form>
    <p>@copy('pages.shared.issues.emergency.attest-body')</p>
    <form method="post" action="{{ $attestRoute }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
        @csrf
        <label class="checkbox-label"><input type="checkbox" name="attested" value="1" required> @copy('pages.shared.issues.emergency.attest-confirm')</label>
        <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.attest.close()" :disabled="busy">@copy('pages.shared.issues.force.cancel')</button><button type="submit" class="button-danger" :disabled="busy">@copy('pages.shared.issues.emergency.attest-submit')</button></div>
    </form>
</x-aeris::modal>
