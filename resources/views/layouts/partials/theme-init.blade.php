{{-- Applies the saved colour theme before the first paint. Keep in sync with resources/js/theme.js. --}}
<script>
    (function () {
        var mode = 'system';
        try { mode = localStorage.getItem('aeris-theme') || 'system'; } catch (error) {}
        var dark = mode === 'dark' || (mode !== 'light' && matchMedia('(prefers-color-scheme: dark)').matches);
        document.documentElement.classList.toggle('dark', dark);
        document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
    })();
</script>
