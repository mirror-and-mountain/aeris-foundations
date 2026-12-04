@extends('aeris::sites.layout')

@section('content')
    @if ($showSetup ?? false) @include('aeris::management.setup-introduction') @endif
    @isset($workerCount)<div class="dashboard-grid">@include('aeris::management.workers-card')</div>@endisset
    <livewire:site-list />
@endsection
