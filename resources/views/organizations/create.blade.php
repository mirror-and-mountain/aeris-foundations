@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.organizations.create.create-an-organization'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.create.breadcrumb')"><a href="{{ route('organizations.index') }}">@copy('pages.organizations.create.organizations')</a> / <span aria-current="page">@copy('pages.organizations.create.create')</span></nav>
    <h1>@copy('pages.organizations.create.create-an-organization') @include('aeris::guides.trigger', ['guide' => 'organizations.create.create-an-organization', 'title' => \MM\Aeris\Support\Copy::text('pages.organizations.create.create-an-organization')])</h1>

    <livewire:organization-manager :creation-only="true" />
@endsection
