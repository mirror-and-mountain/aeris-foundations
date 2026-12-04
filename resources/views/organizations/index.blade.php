@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('organizations.index.organizations'))

@section('content')
    <livewire:organization-manager />
@endsection
