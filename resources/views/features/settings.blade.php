@extends('aeris::layouts.app')
@section('title', $feature->title)
@section('content')
    @if ($organization !== null)
        @include('aeris::organizations.navigation')
    @else
        @include('aeris::settings.navigation', ['activeTab' => null])
    @endif
    <h2>{{ $feature->title }}</h2>
    <form class="card" method="post" action="{{ $organization === null ? route('settings.extensions.update', $feature->id) : route('organizations.extensions.update', ['organization' => $organization, 'feature' => $feature->id]) }}">
        @csrf
        @method('PUT')
        @foreach ($fields as $key => $field)
            @php
                $id = 'feature-'.$key;
                $name = 'feature_settings['.$key.']';
                $errorKey = 'feature_settings.'.$key;
                $value = $field->secret ? '' : old($errorKey, $values[$key]);
            @endphp
            <div class="form-field">
                @if ($field->type === 'checkbox' && ! $field->secret)
                    <input type="hidden" name="{{ $name }}" value="0">
                    <label class="checkbox-label" for="{{ $id }}"><input id="{{ $id }}" name="{{ $name }}" type="checkbox" value="1" @checked($value)> {{ $field->label }}</label>
                @else
                    <label for="{{ $id }}">{{ $field->label }}</label>
                    @if ($field->type === 'textarea' && ! $field->secret)
                        <textarea id="{{ $id }}" name="{{ $name }}" rows="4" @if ($errors->has($errorKey)) aria-invalid="true" @endif>{{ $value }}</textarea>
                    @elseif ($field->type === 'select')
                        <select id="{{ $id }}" name="{{ $name }}" @if ($errors->has($errorKey)) aria-invalid="true" @endif>
                            @foreach ($field->options as $option => $label)
                                <option value="{{ $option }}" @selected($value === $option)>{{ $label }}</option>
                            @endforeach
                        </select>
                    @else
                        <input id="{{ $id }}" name="{{ $name }}" type="{{ $field->secret ? 'password' : $field->type }}" value="{{ $value }}" @if ($field->secret) autocomplete="new-password" @endif @if ($errors->has($errorKey)) aria-invalid="true" @endif>
                    @endif
                @endif
                @if ($field->help !== '') <p class="muted">{{ $field->help }}</p> @endif
                @error($errorKey)<p class="field-error">{{ $message }}</p>@enderror
            </div>
        @endforeach
        <div class="card-footer">
            <button class="button" type="submit">@copy('pages.settings.edit.button-save-settings')</button>
        </div>
    </form>
@endsection
