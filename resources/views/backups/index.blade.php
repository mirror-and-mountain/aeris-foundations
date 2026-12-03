@extends('aeris::sites.layout')

@section('title', 'Backups')

@section('content')
    <h1>Backups</h1>
    <p class="muted">Your saved backups, including those from deleted sites.</p>
    <p class="muted">Restore a backup from its site page. Backups from removed sites remain available for safekeeping and deletion.</p>
    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <form method="get" action="{{ route('backups.index') }}" class="card directory-filters">
        @include('aeris::backups.filters', ['localFilters' => false, 'tableId' => 'global'])
        <button type="submit">Filter</button>
        <a href="{{ route('backups.index') }}">Clear filters</a>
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
