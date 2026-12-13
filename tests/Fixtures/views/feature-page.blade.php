<x-aeris::card>
    <x-slot:header><h2>Extension content</h2></x-slot:header>
    <p>{{ $reference }}</p>
    <x-aeris::guide name="tests.example.overview" />
    <x-aeris::form name="tests.feedback" action="/feedback">
        <button type="submit">Send feedback</button>
    </x-aeris::form>
</x-aeris::card>
