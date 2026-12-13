@props(['name', 'operation' => 'create', 'method' => 'post', 'record' => null])
@php
    $formMethod = strtolower($method);
    if (! in_array($formMethod, ['get', 'post', 'put', 'patch', 'delete'], true)) {
        throw new \InvalidArgumentException('Unsupported Aeris form method.');
    }
@endphp
<form {{ $attributes->class(['card']) }} method="{{ $formMethod === 'get' ? 'get' : 'post' }}">
    @if ($formMethod !== 'get')
        @csrf
        @if ($formMethod !== 'post') @method(strtoupper($formMethod)) @endif
    @endif
    @include('aeris::forms.fields', ['form' => $name, 'operation' => $operation, 'record' => $record])
    {{ $slot }}
</form>
