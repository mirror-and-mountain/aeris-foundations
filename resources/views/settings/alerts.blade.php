@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.alerts.title'))

@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'alerts'])
    @include('aeris::alerts.preferences', ['alertAction' => route('settings.alerts.update')])
@endsection
