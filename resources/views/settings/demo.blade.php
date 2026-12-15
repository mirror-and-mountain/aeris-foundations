@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.settings.demo.title'))

@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'demo'])
    <h2>@copy('pages.settings.demo.title')</h2>
    <p class="notice">@copy('pages.settings.edit.demo-site-incomplete')</p>
    @if ($source)
        <p>@copy('pages.settings.demo.source'): <a href="{{ route('organizations.sites.show', [$source->organization_id, $source->id]) }}">{{ $source->title }}</a></p>
        <p class="muted">@copy('pages.settings.demo.source-help')</p>
    @elseif ($sourceCandidates->isEmpty())
        <p class="notice">@copy('pages.settings.demo.source-none')</p>
    @else
        <form class="card" method="post" action="{{ route('settings.demo.source.store') }}">
            @csrf
            <label for="demo_source_site_id">@copy('pages.settings.demo.source')</label>
            <select id="demo_source_site_id" name="site_id" required>
                @foreach ($sourceCandidates as $candidate)
                    <option value="{{ $candidate->id }}" @selected((int) old('site_id') === $candidate->id)>{{ $candidate->organization->name }} / {{ $candidate->title }}</option>
                @endforeach
            </select>
            <p class="muted">@copy('pages.settings.demo.source-warning')</p>
            <div class="form-actions"><button class="button" type="submit">@copy('pages.settings.demo.create-source')</button></div>
        </form>
    @endif
    <form class="card" method="post" action="{{ route('settings.demo.update') }}">
        @csrf
        @method('PUT')
        <label for="demo_lifetime_seconds">@copy('pages.settings.demo.lifetime')</label>
        <input id="demo_lifetime_seconds" name="demo_lifetime_seconds" type="number" min="1" max="9223372036" value="{{ old('demo_lifetime_seconds', $settings->demo_lifetime_seconds ?? 3600) }}" required>
        <label for="demo_reset_tables">@copy('pages.settings.demo.tables')</label>
        <p class="muted">@copy('pages.settings.demo.tables-help')</p>
        <textarea id="demo_reset_tables" name="demo_reset_tables" rows="8">{{ old('demo_reset_tables', implode("\n", $settings->demo_reset_tables ?? [])) }}</textarea>
        <div class="form-actions"><button class="button" type="submit">@copy('pages.settings.edit.button-save-settings')</button></div>
    </form>
    @if ($source)
        <section class="card" aria-labelledby="demo-test-heading">
            <h3 id="demo-test-heading">@copy('pages.settings.demo.test-title')</h3>
            <p>@copy('pages.settings.demo.test-help')</p>
            @if ($demoTokens->isNotEmpty())
                <form method="post" action="{{ route('settings.demo.tests.store') }}" x-data="{busy:false}" x-on:submit="if(busy) $event.preventDefault(); else busy = true">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    <label for="demo_api_token">@copy('pages.settings.demo.test-token')</label>
                    <select id="demo_api_token" name="api_token_id" required aria-describedby="demo-token-help">
                        @foreach ($demoTokens as $token)
                            <option value="{{ $token->id }}" @selected((string) old('api_token_id') === (string) $token->id)>{{ $token->label }}</option>
                        @endforeach
                    </select>
                    <p class="muted" id="demo-token-help">@copy('pages.settings.demo.test-token-help')</p>
                    <div class="form-actions"><button type="submit" :disabled="busy">@copy('pages.settings.demo.test-create')</button></div>
                </form>
            @else
                <p>@copy('pages.settings.demo.test-no-tokens')</p>
                <div class="form-actions"><a class="button button-secondary" href="{{ route('settings.api') }}">@copy('pages.settings.demo.test-api-settings')</a></div>
            @endif
        </section>
    @endif
    <section class="card" aria-labelledby="demo-history-heading">
        <h3 id="demo-history-heading">@copy('pages.settings.demo.history')</h3>
        <p class="muted">@copy('pages.settings.demo.history-help')</p>
        <div class="form-actions"><a class="button button-secondary" href="{{ route('settings.demo') }}">@copy('pages.settings.demo.refresh')</a></div>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th scope="col">@copy('pages.settings.demo.clone')</th><th scope="col">@copy('pages.settings.demo.status')</th><th scope="col">@copy('pages.settings.demo.lifetime')</th><th scope="col">@copy('pages.settings.demo.expires')</th><th scope="col">@copy('pages.settings.demo.actions')</th></tr></thead>
                <tbody>
                @forelse ($demoRequests as $demo)
                    @php
                        $expired = $demo->state === 'ready' && $demo->expires_at !== null && ! $demo->expires_at->isFuture();
                        $state = $expired ? 'expired' : $demo->state;
                    @endphp
                    <tr>
                        <td>{{ $demo->slug }}<span class="site-meta">{{ $demo->id }}</span></td>
                        <td><span class="status status-{{ $state }}">{{ \MM\Aeris\Support\Copy::text('pages.settings.demo.states.'.$state) }}</span>
                            @if ($demo->phase !== $demo->state)<span class="site-meta">{{ $demo->phase === 'cleaned' ? \MM\Aeris\Support\Copy::text('pages.settings.demo.cleaned') : ucfirst(str_replace('_', ' ', $demo->phase)) }}</span>@endif
                            @if ($demo->error)<span class="site-meta">{{ $demo->error }}</span>@endif
                        </td>
                        <td>{{ \MM\Aeris\Support\Copy::text('pages.settings.demo.lifetime-value', ['seconds' => $demo->lifetime_seconds]) }}</td>
                        <td>{{ $demo->expires_at?->utc()->format('Y-m-d H:i:s') ?? \MM\Aeris\Support\Copy::text('pages.settings.demo.pending-expiry') }}</td>
                        <td>
                            @if ($state === 'ready')
                                <div class="form-actions">
                                    <a class="button button-secondary" href="{{ $demo->url }}" target="_blank" rel="noopener noreferrer">@copy('pages.settings.demo.open')</a>
                                    @if ($demoTokens->contains('id', $demo->api_token_id) && in_array($demo->id, $claimableDemoIds, true))
                                        <form method="post" action="{{ route('settings.demo.tests.credentials', $demo) }}">
                                            @csrf
                                            <button type="submit" class="button-secondary">@copy('pages.settings.demo.claim')</button>
                                        </form>
                                    @endif
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">@copy('pages.settings.demo.empty')</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
