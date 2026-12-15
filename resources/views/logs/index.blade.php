@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.settings.logs.title'))

@section('content')
    <h1>@copy('pages.settings.logs.title')</h1>
    <p class="muted">@copy('pages.settings.logs.description')</p>
    @if (in_array('aeris-operations', $channels, true) || in_array('aeris-mail', $channels, true) || in_array('aeris-stripe', $channels, true))
        <nav class="section-nav" aria-label="@copy('pages.settings.logs.view-label')">
            @if (in_array('aeris-operations', $channels, true))
                <a href="{{ route('logs.index', array_merge(request()->only(['severity', 'from', 'to', 'q']), ['view' => 'simple'])) }}" @if ($viewMode === 'simple') aria-current="page" @endif>@copy('pages.settings.logs.simple')</a>
            @endif
            <a href="{{ route('logs.index', array_merge(request()->only(['severity', 'from', 'to', 'q']), ['view' => 'verbose', 'channel' => $selected])) }}" @if ($viewMode === 'verbose') aria-current="page" @endif>@copy('pages.settings.logs.verbose')</a>
            @if (in_array('aeris-mail', $channels, true))
                <a href="{{ route('logs.index', ['view' => 'mail']) }}" @if ($viewMode === 'mail') aria-current="page" @endif>@copy('pages.alerts.mail-log')</a>
            @endif
            @if ($stripeVisible && in_array('aeris-stripe', $channels, true))
                <a href="{{ route('logs.index', ['view' => 'stripe']) }}" @if ($viewMode === 'stripe') aria-current="page" @endif>@copy('pages.settings.logs.stripe')</a>
            @endif
        </nav>
        @if ($viewMode === 'simple')<p class="muted">@copy('pages.settings.logs.simple-description')</p>@endif
    @endif
    @if ($viewMode === 'mail')<p class="muted">@copy('pages.alerts.mail-description')</p>@endif
    @if ($viewMode === 'stripe')<p class="muted">@copy('pages.settings.logs.stripe-description')</p>@endif
    @if ($error)
        <p class="notice error" role="alert">@copy('pages.settings.logs.unavailable') {{ $error }}</p>
    @endif
    @if (! $error && ! count($channels))
        <p>@copy('pages.settings.logs.no-channels')</p>
    @endif
    @if (count($channels))
        @if ($errors->any())
            <p class="notice error" role="alert">@copy('pages.settings.logs.invalid-filters')</p>
        @endif
        <form method="get" action="{{ route('logs.index') }}" class="card filter-bar">
            <input type="hidden" name="view" value="{{ $error ? 'verbose' : $viewMode }}">
            @if ($viewMode === 'verbose' || $error)
                <div>
                    <label for="channel">@copy('pages.settings.logs.channel')</label>
                    <select id="channel" name="channel">
                        @foreach ($channels as $channel)
                            <option value="{{ $channel }}" @selected($channel === $selected)>{{ $channel }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div>
                <label for="severity">@copy('pages.settings.logs.severity')</label>
                <select id="severity" name="severity">
                    <option value="">@copy('pages.settings.logs.all-severities')</option>
                    @foreach ($levels as $level)
                        <option value="{{ $level }}" @selected(request('severity') === $level)>{{ $level }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="from">@copy('pages.settings.logs.from')</label>
                <input id="from" type="date" name="from" value="{{ request('from') }}">
            </div>
            <div>
                <label for="to">@copy('pages.settings.logs.to')</label>
                <input id="to" type="date" name="to" value="{{ request('to') }}">
            </div>
            <div>
                <label for="q">@copy('pages.settings.logs.search')</label>
                <input id="q" type="search" name="q" maxlength="200" value="{{ request('q') }}">
            </div>
            <button class="button" type="submit">@copy('pages.settings.logs.filter')</button>
        </form>
    @endif
    @if ($result !== null)
        <p class="muted">@copy('pages.settings.logs.window')</p>
        @if ($result['partial'])
            <p class="notice warning" role="status">@copy('pages.settings.logs.partial')</p>
        @endif
        @if (count($result['entries']))
            <div x-data>
                <div class="card table-scroll">
                    <table class="data-table">
                        <thead><tr>
                            <th scope="col">@copy('pages.settings.logs.timestamp')</th>
                            <th scope="col">@copy('pages.settings.logs.severity')</th>
                            <th scope="col">@copy('pages.settings.logs.summary')</th>
                            <th scope="col">{{ \MM\Aeris\Support\Copy::text($viewMode === 'mail' ? 'pages.alerts.recipient' : 'pages.settings.logs.reference') }}</th>
                            @if ($viewMode === 'mail')<th scope="col">@copy('pages.alerts.subject')</th>@endif
                            <th scope="col">@copy('pages.settings.logs.inspect')</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($result['entries'] as $entry)
                                <tr>
                                    <td>{{ $entry['timestamp'] }}</td>
                                    <td>{{ $entry['severity'] }}</td>
                                    <td>{{ $entry['summary'] }}</td>
                                    <td>{{ $entry['reference'] ?: '—' }}</td>
                                    @if ($viewMode === 'mail')<td class="max-w-sm [overflow-wrap:anywhere]">{{ $entry['subject'] ?? '—' }}</td>@endif
                                    <td><button type="button" class="button-secondary" x-cloak aria-label="@copy('pages.settings.logs.inspect') {{ $entry['timestamp'] }} {{ $entry['severity'] }}" data-entry="{{ $entry['text'] }}" x-on:click="$refs.entryText.textContent = $el.dataset.entry; $refs.inspectLog.showModal()">@copy('pages.settings.logs.inspect')</button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-aeris::modal x-ref="inspectLog" aria-labelledby="inspect-log-heading" x-on:keydown.escape.capture.stop.prevent="$refs.inspectLog.close()">
                    <div class="dialog-header">
                        <h3 id="inspect-log-heading">@copy('pages.settings.logs.entry')</h3>
                        <button type="button" class="dialog-close" aria-label="@copy('pages.settings.logs.close')" x-on:click="$refs.inspectLog.close()" autofocus>×</button>
                    </div>
                    <pre x-ref="entryText" class="whitespace-pre-wrap [overflow-wrap:anywhere]"></pre>
                    <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.inspectLog.close()">@copy('pages.settings.logs.close')</button></div>
                </x-aeris::modal>
            </div>
        @else
            <p>@copy('pages.settings.logs.empty')</p>
        @endif
    @endif
@endsection
