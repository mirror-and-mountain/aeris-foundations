@extends('aeris::layouts.app')

@section('title', $site->title)

@section('content')
    @if ($localSite)
        <livewire:local-site-record :site-id="$site->id" />
    @else
        @include('aeris::sites.partials.record-content')
    @endif
@endsection
