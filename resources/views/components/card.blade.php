<section {{ $attributes->class(['card']) }}>
    @isset($header)
        <header class="card-header">{{ $header }}</header>
    @endisset
    {{ $slot }}
    @isset($footer)
        <footer class="card-footer">{{ $footer }}</footer>
    @endisset
</section>
