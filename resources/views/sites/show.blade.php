@extends('aeris::sites.layout')

@section('title', $site->title)

@section('content')
    @if ($localSite)
        <livewire:local-site-record :site-id="$site->id" />
    @else
        @include('aeris::sites.record-content')
    @endif
@endsection
