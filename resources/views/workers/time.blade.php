@if ($at)
    <time datetime="{{ $at->toIso8601String() }}" title="{{ $at->format('j M Y, H:i:s T') }}">{{ $at->diffForHumans() }}</time>
@else
    @copy('pages.workers.time.text-never')
@endif
