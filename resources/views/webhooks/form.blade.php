@php($selected = old('events', $endpoint?->events ?? []))
<label for="{{ $prefix }}-url">@copy('pages.settings.webhooks.url')</label>
<input id="{{ $prefix }}-url" name="url" type="url" maxlength="2048" required placeholder="https://" value="{{ old('url', $endpoint?->url) }}" aria-describedby="{{ $prefix }}-url-help">
<p class="muted" id="{{ $prefix }}-url-help">@copy('pages.settings.webhooks.url-help')</p>
<label for="{{ $prefix }}-label">@copy('pages.settings.webhooks.label')</label>
<input id="{{ $prefix }}-label" name="label" maxlength="100" value="{{ old('label', $endpoint?->label) }}">
<fieldset>
    <legend>@copy('pages.settings.webhooks.events')</legend>
    @foreach (collect($events)->groupBy(fn ($event) => strstr($event, '.', true)) as $group => $groupEvents)
        <fieldset class="webhook-event-group" x-data>
            <legend>{{ \MM\Aeris\Support\Copy::text('pages.settings.webhooks.groups.'.$group) }}</legend>
            <label class="checkbox-label"><input type="checkbox" @checked(collect($groupEvents)->every(fn ($event) => in_array($event, $selected, true)))
                x-on:change="$el.closest('fieldset').querySelectorAll('input[name=\'events[]\']').forEach(box => box.checked = $el.checked)"> @copy('pages.settings.webhooks.select-all')</label>
            @foreach ($groupEvents as $event)
                <label class="checkbox-label"><input type="checkbox" name="events[]" value="{{ $event }}" @checked(in_array($event, $selected, true))>
                    <span><code>{{ $event }}</code> <span class="muted">{{ \MM\Aeris\Support\Copy::text('pages.settings.webhooks.event-names.'.$event) }}</span></span></label>
            @endforeach
        </fieldset>
    @endforeach
</fieldset>
