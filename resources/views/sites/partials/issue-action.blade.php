@php($actionId = 'issue-'.$issueKey.'-'.str_replace('.', '-', $action['key']))
@if ($action['partial'])
    @include($action['partial']['view'], $action['partial']['data'])
@elseif ($action['href'])
    <a class="icon-action" href="{{ $action['href'] }}" title="{{ $action['label'] }}" aria-label="{{ $action['label'] }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-{{ $action['icon'] }}"></use></svg></a>
@elseif ($action['confirm'])
    <div x-data="{ busy: false }">
        <button type="button" class="icon-action @if ($action['danger']) danger @endif" title="{{ $action['label'] }}" aria-label="{{ $action['label'] }}" x-on:click="$refs.dialog.showModal()"><svg class="action-icon" aria-hidden="true"><use href="#icon-{{ $action['icon'] }}"></use></svg></button>
        <x-aeris::modal class="dialog-sm" x-ref="dialog" aria-labelledby="{{ $actionId }}" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.dialog.close()">
            <div class="dialog-header"><h3 id="{{ $actionId }}">{{ $action['confirm']['title'] }}</h3></div>
            <p>{{ $action['confirm']['body'] }}</p>
            <form method="post" action="{{ $action['url'] }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                @csrf
                @foreach ($action['fields'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                @isset($action['confirm']['checkbox'])
                    <label class="checkbox-label"><input type="checkbox" name="{{ $action['confirm']['checkbox']['name'] }}" value="1" required> {{ $action['confirm']['checkbox']['label'] }}</label>
                @endisset
                @isset($action['confirm']['typed'])
                    <label>{{ $action['confirm']['typed']['label'] }}<input name="confirmation" required autocomplete="off"></label>
                @endisset
                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.dialog.close()" :disabled="busy">@copy('pages.shared.issues.force.cancel')</button><button type="submit" class="{{ $action['danger'] ? 'button-danger' : '' }}" :disabled="busy">{{ $action['confirm']['submit'] }}</button></div>
            </form>
        </x-aeris::modal>
    </div>
@elseif ($action['url'])
    <form method="post" action="{{ $action['url'] }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
        @csrf
        @foreach ($action['fields'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
        <button type="submit" class="icon-action @if ($action['danger']) danger @endif" title="{{ $action['label'] }}" aria-label="{{ $action['label'] }}" :disabled="busy"><svg class="action-icon" aria-hidden="true"><use href="#icon-{{ $action['icon'] }}"></use></svg></button>
    </form>
@endif
