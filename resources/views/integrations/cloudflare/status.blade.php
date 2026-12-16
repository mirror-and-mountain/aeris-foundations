@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.settings.cloudflare.text-cloudflare-status'))
@section('content')
    @include('aeris::components.notice-source', ['modelMessages' => isset($error) ? [$error] : [], 'noticeSource' => 'cloudflare'])
    @include('aeris::settings.navigation', ['activeTab' => 'integrations'])
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('settings.integrations.cloudflare') }}">@copy('pages.integrations.cloudflare.text-cloudflare')</a> / <span aria-current="page">@copy('pages.settings.cloudflare.text-cloudflare-status')</span></nav>
    <h2>@copy('pages.settings.cloudflare.text-cloudflare-status') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.status.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.settings.cloudflare.text-cloudflare-status')])</h2>
    <form class="card" method="post" action="{{ route('settings.cloudflare.check') }}">
        @csrf
        <label for="type">@copy('pages.settings.cloudflare.label-resource')</label>
        <select id="type" name="type">
            <option value="hostname">@copy('pages.settings.cloudflare.option-custom-hostname')</option>
            <option value="tunnel">@copy('pages.settings.cloudflare.option-tunnel')</option>
        </select>
        <label for="id">@copy('pages.settings.cloudflare.label-resource-id')</label>
        <input id="id" name="id" required>
        <button class="button" type="submit">@copy('pages.settings.cloudflare.button-check-status')</button>
    </form>
    @if (isset($result))
        <div class="card">
            @if ($type === 'hostname')
                <p>@copy('pages.settings.cloudflare.p-hostname') {{ $result['hostname'] }}</p>
                <p>@copy('pages.settings.cloudflare.p-hostname-status') {{ $result['status'] }}</p>
                <p>@copy('pages.settings.cloudflare.p-certificate-status') {{ $result['certificate'] }}</p>
            @else
                <p>@copy('pages.settings.cloudflare.p-tunnel') {{ $result['name'] }}</p>
                <p>@copy('pages.settings.cloudflare.p-tunnel-status') {{ $result['status'] }}</p>
            @endif
        </div>
    @endif
@endsection
