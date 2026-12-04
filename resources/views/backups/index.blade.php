@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('backups.index.text-backups'))

@section('content')
    <h1>@copy('backups.index.text-backups') @include('aeris::guides.trigger', ['guide' => 'backups.index.overview', 'title' => \MM\Aeris\Support\Copy::text('backups.index.text-backups')])</h1>
    <form method="get" action="{{ route('backups.index') }}" class="card directory-filters">
        @include('aeris::backups.filters', ['localFilters' => false, 'tableId' => 'global'])
        <button type="submit">@copy('backups.index.button-filter')</button>
        <a href="{{ route('backups.index') }}">@copy('backups.index.a-clear-filters')</a>
    </form>
    <div class="card">
        @include('aeris::backups.table', [
            'tableId' => 'global', 'localFilters' => false, 'userArea' => false,
            'canDeleteBackups' => auth('management')->user()->role !== \MM\Aeris\Enums\PortalRole::ViewOnly,
            'deleteRoute' => 'backups.destroy', 'deleteParameters' => [],
        ])
    </div>
    {{ $backups->links() }}
@endsection
