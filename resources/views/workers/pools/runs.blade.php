@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.infrastructure-runs.title'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'pools'])
    <h2>@copy('pages.infrastructure-runs.title')</h2>
    <p class="notice">@copy('pages.infrastructure-runs.help', ['pool' => $pool->name])</p>
    @if (!config('aeris.github_infrastructure.repository'))
        <p>@copy('pages.infrastructure-runs.setup')</p>
    @elseif ($pool->enabled)
        <form method="POST" action="{{ route('infrastructure.runs.store', $pool) }}">
            @csrf
            <p>{{ config('aeris.github_infrastructure.repository') }} / {{ config('aeris.github_infrastructure.workflow') }} @ {{ config('aeris.github_infrastructure.ref') }} ({{ config('aeris.github_infrastructure.environment') }})</p>
            <label for="profile">@copy('pages.infrastructure-runs.profile')</label>
            <input name="profile" id="profile" value="{{ old('profile', $profile) }}" maxlength="64" required>
            <label for="private_address">@copy('pages.infrastructure-runs.address')</label>
            <input name="private_address" id="private_address" value="{{ old('private_address') }}" maxlength="18" required>
            <input type="hidden" name="preflight" value="0">
            <label class="checkbox-label"><input type="checkbox" name="preflight" value="1" @checked(old('preflight'))> @copy('pages.infrastructure-runs.check')</label>
            <button type="submit">@copy('pages.infrastructure-runs.dispatch')</button>
        </form>
    @endif
    @if ($runs->isNotEmpty())
        <h3>@copy('pages.infrastructure-runs.history')</h3>
        @foreach ($runs as $run)
            <div class="card">
                <strong>@copy($run->preflight ? 'pages.infrastructure-runs.preflight' : 'pages.infrastructure-runs.preview') / {{ $run->status }}</strong>
                <p>{{ $run->created_at }} / {{ $run->profile }} / {{ $run->private_address }}</p>
                <code>{{ $run->id }}</code>
                @if ($run->run_id)
                    <a href="https://github.com/{{ $run->repository }}/actions/runs/{{ $run->run_id }}">{{ $run->repository }} #{{ $run->run_id }}</a>
                    @if ($run->repository === config('aeris.github_infrastructure.repository'))
                        <form method="POST" action="{{ route('infrastructure.runs.refresh', [$pool, $run->id]) }}">
                            @csrf
                            <button type="submit">@copy('pages.infrastructure-runs.refresh')</button>
                        </form>
                    @endif
                @endif
            </div>
        @endforeach
    @endif
@endsection
