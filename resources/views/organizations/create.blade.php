@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('organizations.create.create-an-organization'))
@section('content')
    <nav aria-label="@copy('organizations.create.breadcrumb')"><a href="{{ route('organizations.index') }}">@copy('organizations.create.organizations')</a> / <span aria-current="page">@copy('organizations.create.create')</span></nav>
    <h1>@copy('organizations.create.create-an-organization') @include('aeris::guides.trigger', ['guide' => 'organizations.create.create-an-organization', 'title' => \MM\Aeris\Support\Copy::text('organizations.create.create-an-organization')])</h1>

    <livewire:organization-manager :creation-only="true" />
@endsection
