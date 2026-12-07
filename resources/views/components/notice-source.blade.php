@php
    $noticeSource = $noticeSource ?? 'page';
    $sourceMessages = collect($modelMessages ?? [])->filter()->map(fn ($message) => \MM\Aeris\Support\LegacyMessage::text($message))->unique()->values()->all();
    $sourceErrors = $errors ?? new \Illuminate\Support\ViewErrorBag;
    $sourceRequestMessages = $requestMessages ?? collect($sourceErrors instanceof \Illuminate\Support\ViewErrorBag ? $sourceErrors->getBags() : [$sourceErrors])->flatMap(fn ($bag) => $bag->all())->all();
    $sourceRequestMessages = collect($sourceRequestMessages)->map(fn ($message) => \MM\Aeris\Support\LegacyMessage::text($message));
    $sourcePayload = ['source' => $noticeSource, 'messages' => collect($sourceMessages)->merge($sourceRequestMessages)->unique()->values()->all(), 'status' => $notice ?? null];
@endphp
<script type="application/json" data-notice-source="{{ $noticeSource }}">{!! json_encode($sourcePayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
@push('page-notices')
    @include('aeris::components.page-notices', ['modelMessages' => $sourceMessages, 'reviewAnchor' => $reviewAnchor ?? null])
@endpush
