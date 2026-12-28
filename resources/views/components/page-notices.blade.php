@php
    $pageMessages = collect($modelMessages ?? []);
    $viewErrors = $errors ?? new \Illuminate\Support\ViewErrorBag;
    $requestMessages = $requestMessages ?? collect($viewErrors instanceof \Illuminate\Support\ViewErrorBag ? $viewErrors->getBags() : [$viewErrors])->flatMap(fn ($bag) => $bag->all())->all();
    $pageMessages = $pageMessages->merge($requestMessages);
    if (! isset($modelMessages)) {
        foreach (['connection_error', 'update_error'] as $field) {
            if (isset($worker) && $worker instanceof \MM\Aeris\Workers\Models\WorkerConnection && $worker->{$field}) $pageMessages->push($worker->{$field});
        }
        foreach ($backups ?? [] as $backup) {
            if ($backup->error) $pageMessages->push($backup->error);
        }
        foreach ([$discovery['error'] ?? null, $editorError ?? null, $addressError ?? null] as $message) {
            if ($message) $pageMessages->push($message);
        }
    }
    $requestMessages = collect($requestMessages)->map(fn ($message) => \MM\Aeris\Support\LegacyMessage::text($message))->unique()->values()->all();
    $pageMessages = $pageMessages->filter()->map(fn ($message) => \MM\Aeris\Support\LegacyMessage::text($message))->unique()->values()->all();
    $pageStatus = session('status') ?: ($notice ?? null);
    if (in_array($pageStatus, $pageMessages, true)) $pageStatus = null;
    $noticeDetails = $noticeDetails ?? true;
@endphp
<section class="page-notices" data-page-notices aria-label="@copy('pages.shared.notices.region')">
    <script type="application/json" data-notice-request>{!! json_encode($requestMessages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
    <script type="application/json" data-notice-source="{{ $noticeSource ?? 'page' }}">{!! json_encode(['source' => $noticeSource ?? 'page', 'messages' => array_values(array_diff($pageMessages, $requestMessages))], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
    <div class="notice error page-notice" data-notice-error @if (! $pageMessages) hidden @endif>
        <div role="alert"><strong>@copy('pages.shared.notices.error-heading')</strong><p data-notice-summary>{{ $pageMessages[0] ?? '' }}</p></div>
        <div class="page-notice-actions">
            @if ($noticeDetails)<button type="button" class="button-secondary" data-notice-open>@copy('pages.shared.notices.details')</button>@endif
            <button type="button" class="dialog-close" data-notice-dismiss="error" aria-label="@copy('pages.shared.notices.dismiss')">&times;</button>
        </div>
    </div>
    <div class="notice {{ session('status_type') === 'warning' ? 'warning' : 'success' }} page-notice" data-notice-status @if (! $pageStatus) hidden @endif>
        <span role="status" data-notice-status-text>{{ $pageStatus }}</span>
        <div class="page-notice-actions">
            <a data-notice-reload href="{{ url()->current() }}" hidden>@copy('pages.shared.notices.reload')</a>
            <button type="button" class="dialog-close" data-notice-dismiss="status" aria-label="@copy('pages.shared.notices.dismiss')">&times;</button>
        </div>
    </div>
    @if ($noticeDetails)
    <x-aeris::modal data-notice-dialog aria-labelledby="page-error-heading">
        <div class="dialog-header">
            <h2 id="page-error-heading">@copy('pages.shared.notices.error-heading')</h2>
            <button type="button" class="dialog-close" data-notice-close aria-label="@copy('pages.shared.notices.close')">&times;</button>
        </div>
        <ul class="notice-details" data-notice-details>@foreach ($pageMessages as $message)<li>{{ $message }}</li>@endforeach</ul>
        @if ($reviewAnchor ?? null)
            <p><a href="{{ $reviewAnchor }}" data-notice-close>@copy('pages.sites.show.operation-review.open-review')</a></p>
        @endif
        @include('aeris::components.support-contact')
        <div class="dialog-actions"><button type="button" data-notice-close autofocus>@copy('pages.shared.notices.close')</button></div>
    </x-aeris::modal>
    @endif
    <noscript>@if ($pageMessages)<ul>@foreach ($pageMessages as $message)<li>{{ $message }}</li>@endforeach</ul>@endif</noscript>
</section>
