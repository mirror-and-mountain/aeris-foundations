@if ($at)
    <time datetime="{{ $at->toIso8601String() }}" title="{{ \MM\Aeris\Support\PortalLocale::date($at, 'j M Y, H:i:s T', 'LL LTS z') }}">{{ $at->diffForHumans() }}</time>
@else
    @copy('pages.workers.time.text-never')
@endif
