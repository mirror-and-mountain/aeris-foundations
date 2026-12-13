@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.integrations.index.text-integrations'))
@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'integrations'])
    <h2>@copy('pages.integrations.index.text-integrations') @include('aeris::guides.trigger', ['guide' => 'integrations.index.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.index.text-integrations')])</h2>
    @foreach ($providers as $provider)
        <x-aeris::card>
            @include($provider->view, ['integration' => $connections->get($provider->provider)])
        </x-aeris::card>
    @endforeach
@endsection
