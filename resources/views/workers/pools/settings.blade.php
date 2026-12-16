@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.worker-pools.settings'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'settings'])
    <h2>@copy('pages.worker-pools.settings') @include('aeris::guides.trigger', ['guide' => 'workers.pools.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.worker-pools.settings')])</h2>
    <form method="POST" action="{{ route('infrastructure.settings.update') }}">
        @csrf @method('PUT')
        <fieldset>
            <legend>@copy('pages.worker-pools.setting')</legend>
            <p class="field-help">@copy('pages.worker-pools.setting-help')</p>
            <label class="checkbox-label"><input type="radio" name="worker_pools_enabled" value="0" @checked((string) old('worker_pools_enabled', $settings->worker_pools_enabled ? '1' : '0') === '0')> @copy('pages.settings.edit.label-disabled')</label>
            <label class="checkbox-label"><input type="radio" name="worker_pools_enabled" value="1" @checked((string) old('worker_pools_enabled', $settings->worker_pools_enabled ? '1' : '0') === '1')> @copy('pages.settings.edit.label-enabled')</label>
        </fieldset>
        <div class="form-actions"><button type="submit">@copy('pages.worker-pools.save-settings')</button></div>
    </form>
@endsection
