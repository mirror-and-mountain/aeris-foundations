@php
    $guideFeatures = app(\MM\Aeris\Features\Features::class);
    $registeredGuide = $guideFeatures->guide($guide);
    $guideView = $registeredGuide === null ? 'aeris::guides.'.$guide : $registeredGuide['guide']->view;
    $title = $title ?? $registeredGuide['guide']->title ?? null;
@endphp
@if ($registeredGuide === null || $guideFeatures->enabled($registeredGuide['feature']->id))
@php($guideDomId = 'aeris-guide-'.\Illuminate\Support\Str::uuid())
<button type="button" class="guide-trigger" data-aeris-guide="{{ $guideDomId }}" data-guide-title="{{ $title }}"
    aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.help.open', ['topic' => $title]) }}"
    aria-haspopup="dialog" aria-controls="aeris-guide-drawer" aria-expanded="false">
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 0 1 5 .3c0 1.7-2.5 2-2.5 3.7M12 16.5h.01"/></svg>
</button>
<template id="{{ $guideDomId }}">@include($guideView)</template>
@endif
