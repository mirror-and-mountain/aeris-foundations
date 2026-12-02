@extends('aeris::sites.layout')

@section('content')
    @if ($showSetup ?? false) @include('aeris::management.setup-introduction') @endif
    <livewire:site-list />
@endsection
