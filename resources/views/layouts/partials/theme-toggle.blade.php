{{-- System / light / dark switcher. Must sit inside an element using x-data="portalShell()". --}}
<div class="theme-toggle" role="group" aria-label="@copy('pages.layout.theme-toggle-label')">
    @foreach (['system' => 'monitor', 'light' => 'sun', 'dark' => 'moon'] as $mode => $icon)
        <button type="button" class="theme-toggle-option" x-on:click="setTheme('{{ $mode }}')" :aria-pressed="(themeMode === '{{ $mode }}').toString()" aria-pressed="{{ $mode === 'system' ? 'true' : 'false' }}" title="{{ \MM\Aeris\Support\Copy::text('pages.layout.theme-'.$mode) }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.layout.theme-'.$mode) }}">
            <svg class="nav-icon" aria-hidden="true"><use href="#icon-{{ $icon }}"></use></svg>
        </button>
    @endforeach
</div>
