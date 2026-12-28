@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.settings.mail.title'))

@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'mail'])
    <p>@copy('pages.settings.mail.description')</p>
    <div class="card-grid">
        @foreach ($audiences as $audience => $mail)
            <section class="card">
                <h2>@copy('pages.settings.mail.'.$audience.'.title')</h2>
                <p class="muted">@copy('pages.settings.mail.'.$audience.'.description')</p>
                @if ($mail['problem'])
                    <div class="notice warning" role="alert">{{ $mail['problem'] }}</div>
                @endif
                @error($audience.'_test')<div class="notice error" role="alert">{{ $message }}</div>@enderror
                <form method="post" action="{{ route('settings.mail.update') }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="audience" value="{{ $audience }}">
                    @if (old('audience') === $audience)
                        @error('mailer')<div class="notice error" role="alert">{{ $message }}</div>@enderror
                    @endif
                    <label for="{{ $audience }}-mailer">@copy('pages.settings.mail.sender')</label>
                    <select id="{{ $audience }}-mailer" name="mailer" required>
                        @foreach ($mail['senders'] as $id => $title)
                            <option value="{{ $id }}" @selected((old('audience') === $audience ? old('mailer', $mail['selected']) : $mail['selected']) === $id)>{{ $title }}</option>
                        @endforeach
                    </select>
                    <label for="{{ $audience }}-from">@copy('pages.settings.mail.from')</label>
                    <input id="{{ $audience }}-from" name="from" type="email" maxlength="254" value="{{ old('audience') === $audience ? old('from', $mail['from']) : $mail['from'] }}">
                    <p class="muted">@copy('pages.settings.mail.from-help', ['address' => (string) $defaultFrom])</p>
                    @if (old('audience') === $audience)
                        @error('from')<div class="notice error" role="alert">{{ $message }}</div>@enderror
                    @endif
                    <label for="{{ $audience }}-from-name">@copy('pages.settings.mail.from-name')</label>
                    <input id="{{ $audience }}-from-name" name="from_name" maxlength="120" value="{{ old('audience') === $audience ? old('from_name', $mail['from_name']) : $mail['from_name'] }}">
                    <p class="muted">@copy('pages.settings.mail.from-name-help', ['name' => (string) $portalName])</p>
                    @if (old('audience') === $audience)
                        @error('from_name')<div class="notice error" role="alert">{{ $message }}</div>@enderror
                    @endif
                    <div class="form-actions"><button type="submit" :disabled="busy">@copy('pages.settings.mail.save')</button></div>
                </form>
                <form method="post" action="{{ route('settings.mail.test') }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                    @csrf
                    <input type="hidden" name="audience" value="{{ $audience }}">
                    <div class="form-actions"><button type="submit" class="button-secondary" :disabled="busy">@copy('pages.settings.mail.send-test')</button></div>
                </form>
            </section>
        @endforeach
    </div>
    <div class="mt-5">
        @include('aeris::alerts.preferences', [
            'alertId' => 'email-alerts',
            'alertAction' => route('settings.alerts.update'),
            'alertTitle' => \MM\Aeris\Support\Copy::text('pages.alerts.title'),
            'alertDescription' => \MM\Aeris\Support\Copy::text('pages.alerts.global-description'),
            'alertRequiredNote' => \MM\Aeris\Support\Copy::text('pages.alerts.global-required-note'),
            'alertRecipients' => $alertGroup?->recipients ?? [],
            'alertSelection' => $alertGroup?->events ?? [],
            'alertOptional' => \MM\Aeris\Alerts\AlertType::portalOptional(),
            'alertRequired' => \MM\Aeris\Alerts\AlertType::portalRequired(),
        ])
    </div>
@endsection
