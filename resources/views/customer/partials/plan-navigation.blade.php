<h1>@copy('pages.services.plans.title')</h1>
<nav class="section-nav" aria-label="@copy('pages.services.plans.title')">
    @foreach ($serviceTypes as $type)
        <a href="{{ route('customer-plans.index', $type->id) }}" @if ($type->id === $serviceType->id) aria-current="page" @endif>{{ $type->plansTitle }}</a>
    @endforeach
</nav>
