@extends('aeris::layouts.app')

@section('title', $site->title)

@section('content')
    @include('aeris::sites.partials.record-content')
@endsection
