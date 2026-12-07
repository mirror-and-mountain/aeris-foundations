@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.settings.backups.title'))

@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'backups'])
    <form class="card" method="post" action="{{ route('settings.backups.update') }}">
        @csrf
        @method('PUT')
        <h2>@copy('pages.settings.backups.heading')</h2>
        <p>@copy('pages.settings.backups.warning')</p>
        <p>@copy('pages.settings.backups.retention')</p>
        @foreach ($policies as $environment => $policy)
            <fieldset>
                <legend>{{ ucfirst($environment) }}</legend>
                <label for="{{ $environment }}-frequency">@copy('pages.settings.backups.frequency')</label>
                <input id="{{ $environment }}-frequency" type="number" min="0" max="8760" required name="policies[{{ $environment }}][frequency_hours]" value="{{ old('policies.'.$environment.'.frequency_hours', $policy['frequency_hours']) }}">
                <label for="{{ $environment }}-count">@copy('pages.settings.backups.count')</label>
                <input id="{{ $environment }}-count" type="number" min="1" max="1000" required name="policies[{{ $environment }}][max_count]" value="{{ old('policies.'.$environment.'.max_count', $policy['max_count']) }}">
                <label for="{{ $environment }}-age">@copy('pages.settings.backups.age')</label>
                <input id="{{ $environment }}-age" type="number" min="1" max="3650" required name="policies[{{ $environment }}][max_age_days]" value="{{ old('policies.'.$environment.'.max_age_days', $policy['max_age_days']) }}">
            </fieldset>
        @endforeach
        <button class="button" type="submit">@copy('pages.settings.backups.save')</button>
    </form>
    <section class="card">
        <h2>@copy('pages.settings.backups.attempts')</h2>
        <p>@copy('pages.settings.backups.attempts-help')</p>
        @forelse ($attempts as $attempt)
            <p>{{ $attempt->site?->slug ?? \MM\Aeris\Support\Copy::text('pages.settings.backups.removed-site') }} — {{ ucfirst($attempt->name) }} — {{ $attempt->scheduled_backup_attempted_at->utc()->format('Y-m-d H:i:s') }} UTC —
                {{ $attempt->scheduled_backup_error ?? \MM\Aeris\Support\Copy::text('pages.settings.backups.queued') }}</p>
        @empty
            <p>@copy('pages.settings.backups.no-attempts')</p>
        @endforelse
    </section>
@endsection
