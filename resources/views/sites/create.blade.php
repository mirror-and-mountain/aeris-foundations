@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.sites.create.create-a-site'))

@section('content')
    <livewire:create-local-site-form />
@endsection
