@props(['name', 'organization' => null])
@foreach (app(\MM\Aeris\Features\Features::class)->cards($name, request(), $organization) as $contribution)
    <x-aeris::card>
        @include($contribution['card']->view, $contribution['data'])
    </x-aeris::card>
@endforeach
