<div class="table-scroll">
    <table {{ $attributes->class(['data-table']) }}>
        <thead>{{ $head }}</thead>
        <tbody>{{ $slot }}</tbody>
    </table>
</div>
