@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.settings.demo.credentials-title'))

@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'demo'])
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('settings.demo') }}">@copy('pages.settings.demo.title')</a> / <span aria-current="page">@copy('pages.settings.demo.credentials-title')</span></nav>
    <h2>@copy('pages.settings.demo.credentials-title')</h2>
    <p class="notice">@copy('pages.settings.demo.credentials-warning')</p>
    <section class="card">
        <dl>
            <dt>@copy('pages.settings.demo.username')</dt><dd><code>{{ $credentials['username'] }}</code></dd>
            <dt>@copy('pages.settings.demo.password')</dt><dd><code>{{ $credentials['password'] }}</code></dd>
        </dl>
        <div class="form-actions">
            <a class="button" href="{{ $credentials['url'] }}" target="_blank" rel="noopener noreferrer">@copy('pages.settings.demo.open')</a>
            <a class="button button-secondary" href="{{ route('settings.demo') }}">@copy('pages.settings.demo.return')</a>
        </div>
    </section>
@endsection
