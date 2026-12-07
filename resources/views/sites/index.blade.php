@extends('aeris::layouts.app')

@section('content')
    @if ($showSetup ?? false) @include('aeris::setup.introduction') @endif
    @isset($workerCount)<div class="card-grid">@include('aeris::dashboard.workers-card')</div>@endisset
    <livewire:site-list />
@endsection
