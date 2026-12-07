<div>
    @if ($canChooseWorker)
        <label for="worker_connection_id">{{ $workerCheckOrganization === null ? \MM\Aeris\Support\Copy::text('pages.sites.show.worker-domain-compatibility.worker') : \MM\Aeris\Support\Copy::text('pages.sites.show.worker-domain-compatibility.assigned-worker') }}</label>
        <select id="worker_connection_id" name="worker_connection_id" @if ($requireSizeBeforeWorker ?? false) :disabled="!currentSize" @endif required>
            <option value="">@copy('pages.sites.show.worker-domain-compatibility.select-a-worker')</option>
            @foreach ($workers as $candidate)
                <option value="{{ $candidate->id }}" @selected(old('worker_connection_id', $defaultWorkerId) == $candidate->id)>{{ $candidate->name }}@if ($candidate->server_label) — {{ $candidate->server_label }}@endif</option>
            @endforeach
        </select>
    @endif
</div>
