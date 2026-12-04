@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('sites.create.create-a-site'))

@section('content')
    <livewire:create-local-site-form />
@endsection
