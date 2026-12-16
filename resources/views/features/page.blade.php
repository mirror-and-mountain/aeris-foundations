@extends('aeris::layouts.app')
@section('title', $page->title)
@section('content')
    @if ($organization !== null)
        <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a> / <span aria-current="page">{{ $page->title }}</span></nav>
        @include('aeris::organizations.navigation')
    @elseif ($page->section === 'settings')
        @include('aeris::settings.navigation', ['activeTab' => null])
    @endif
    <h1>{{ $page->title }}</h1>
    @include($page->view, $data)
    <x-aeris::cards :name="'feature.'.$feature->id.'.'.$page->id" :organization="$organization" />
@endsection
