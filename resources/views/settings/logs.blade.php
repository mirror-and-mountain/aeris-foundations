@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.settings.logs.navigation'))

@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'logs'])
    <form class="card" method="post" action="{{ route('settings.logs.update') }}">
        @csrf @method('PUT')
        <h2>@copy('pages.settings.edit.log-retention')</h2>
        <label for="log_retention_days">@copy('pages.settings.edit.log-retention-days')</label>
        <input id="log_retention_days" name="log_retention_days" type="number" min="1" max="3650" required value="{{ old('log_retention_days', $settings->log_retention_days ?? 30) }}">
        <p>@copy('pages.settings.edit.log-retention-help')</p>
        <button type="submit">@copy('pages.settings.edit.button-save-settings')</button>
    </form>
@endsection
