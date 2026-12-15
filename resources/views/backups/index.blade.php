@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.backups.index.text-backups'))

@section('content')
    @php($infrastructureView = auth('web')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
    @if ($infrastructureView)
        @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'backups'])
    @endif
    <{{ $infrastructureView ? 'h2' : 'h1' }}>@copy('pages.backups.index.text-backups') @include('aeris::guides.trigger', ['guide' => 'backups.index.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.backups.index.text-backups')])</{{ $infrastructureView ? 'h2' : 'h1' }}>
    <form method="get" action="{{ route('backups.index') }}" class="card filter-bar">
        @include('aeris::backups.filters', ['localFilters' => false, 'tableId' => 'global'])
        <button type="submit">@copy('pages.backups.index.button-filter')</button>
        <a href="{{ route('backups.index') }}">@copy('pages.backups.index.a-clear-filters')</a>
    </form>
    <div class="card">
        @include('aeris::backups.table', [
            'tableId' => 'global', 'localFilters' => false,
            'canDeleteBackups' => auth('web')->user()->role !== \MM\Aeris\Enums\PortalRole::ViewOnly,
            'deleteRoute' => 'backups.destroy', 'deleteParameters' => [],
        ])
    </div>
    {{ $backups->links() }}
@endsection
