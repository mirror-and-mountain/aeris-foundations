@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.organizations.index.organizations'))

@section('content')
    <livewire:organization-manager />
@endsection
