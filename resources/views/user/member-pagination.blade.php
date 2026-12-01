@if ($members->hasPages())
    <nav aria-label="User pages">
        @if ($members->previousPageUrl()) <a href="{{ $members->previousPageUrl() }}">Previous</a> @endif
        <span>Page {{ $members->currentPage() }} of {{ $members->lastPage() }}</span>
        @if ($members->nextPageUrl()) <a href="{{ $members->nextPageUrl() }}">Next</a> @endif
    </nav>
@endif
