@if ($members->hasPages())
    <nav aria-label="@copy('user.member-pagination.user-pages')">
        @if ($members->previousPageUrl()) <a href="{{ $members->previousPageUrl() }}">@copy('user.member-pagination.previous')</a> @endif
        <span>@copy('user.member-pagination.page') {{ $members->currentPage() }} @copy('user.member-pagination.of') {{ $members->lastPage() }}</span>
        @if ($members->nextPageUrl()) <a href="{{ $members->nextPageUrl() }}">@copy('user.member-pagination.next')</a> @endif
    </nav>
@endif
