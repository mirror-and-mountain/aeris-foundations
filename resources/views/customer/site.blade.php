@extends('aeris::layouts.customer')
@section('title', $site->title)
@section('content')
    @include('aeris::sites.partials.record-content')
    @if (in_array($membership->role, ['owner', 'site_admin'], true))
        @include('aeris::customer.partials.site-alerts')
    @endif
@endsection
