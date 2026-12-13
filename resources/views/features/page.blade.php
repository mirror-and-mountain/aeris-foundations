@extends('aeris::layouts.app')
@section('title', $page->title)
@section('content')
    @if ($organization !== null)
        @include('aeris::organizations.navigation')
    @elseif ($page->section === 'settings')
        @include('aeris::settings.navigation', ['activeTab' => null])
    @endif
    <h1>{{ $page->title }}</h1>
    @include($page->view, $data)
    <x-aeris::cards :name="'feature.'.$feature->id.'.'.$page->id" :organization="$organization" />
@endsection
