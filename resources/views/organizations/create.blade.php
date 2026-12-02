@extends('aeris::sites.layout')
@section('title', 'Create an organization')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('organizations.index') }}">Organizations</a> / <span aria-current="page">Create</span></nav>
    <h1>Create an organization</h1>
    <p>Start with a name. You can add people, sites and domains afterwards.</p>
    <livewire:organization-manager :creation-only="true" />
@endsection
