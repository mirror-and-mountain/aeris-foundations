@extends($layout)
@section('title', \MM\Aeris\Support\Copy::text('pages.plan-changes.title'))
@section('content')
    @php
        $terms = $order->plan_snapshot ?? [];
        $period = $terms['period'] ?? 'monthly';
        $money = fn (array $plan) => trim(strtoupper((string) ($plan['currency'] ?? '')).' '.number_format(($plan['price'] ?? 0) / 100, 2));
        $sizes = fn (array $plan) => collect($plan['environments'] ?? [])->map(fn ($size, $name) => config('aeris-copy.pages.sites.show.content.environment-names.'.$name, ucfirst($name)).': '.$size['name'])->implode(' · ');
    @endphp
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')">
        <a href="{{ $back }}">{{ $order->site?->title ?? $order->title }}</a> /
        <span aria-current="page">@copy('pages.plan-changes.title')</span>
    </nav>
    <h1>@copy('pages.plan-changes.title')</h1>
    <p class="text-fg-muted">@copy('pages.plan-changes.description')</p>

    <x-aeris::card>
        <x-slot:header><h2>@copy('pages.plan-changes.current')</h2></x-slot:header>
        <p><strong>{{ $terms['name'] ?? $order->plan?->name ?? '—' }}</strong> · @copy('pages.plan-changes.price-'.$period, ['amount' => $money($terms)])</p>
        <p class="text-fg-muted">@if (isset($terms['location']['name'])){{ $terms['location']['name'] }} · @endif{{ $sizes($terms) }}</p>
    </x-aeris::card>

    @if ($latest)
        <x-aeris::card>
            <x-slot:header><h2>@copy('pages.plan-changes.latest')</h2><span class="status">@copy('pages.plan-changes.states.'.$latest->state)</span></x-slot:header>
            <p>@copy('pages.plan-changes.latest-summary', ['from' => $latest->previous_terms['name'] ?? '—', 'to' => $latest->terms['name'] ?? '—', 'time' => $latest->created_at?->diffForHumans()])</p>
            @if ($latest->active())<p class="text-fg-muted">@copy('pages.plan-changes.method-'.$latest->method.'-running')</p>@endif
            @if ($latest->error)<p class="notice {{ $latest->state === 'failed' ? 'error' : 'warning' }}">{{ $latest->error }}</p>@endif
        </x-aeris::card>
    @endif

    <h2>@copy('pages.plan-changes.available')</h2>
    @if ($blocker)
        <p class="notice warning">{{ $blocker }}</p>
    @elseif ($options === [])
        <p class="notice">@copy('pages.plan-changes.none')</p>
    @endif
    @if (! $blocker && $options !== [])
        <div class="card-grid">
            @foreach ($options as $option)
                @php($plan = $option['plan'])
                <section class="card" aria-labelledby="plan-change-{{ $plan->id }}">
                    <div class="card-header"><h3 id="plan-change-{{ $plan->id }}">{{ $plan->name }}</h3>
                        @if ($plan->id === $order->portal_plan_id)<span class="tag">@copy('pages.plan-changes.current-tag')</span>@endif</div>
                    @php($priced = collect($option['locations'])->firstWhere('terms', '!=', null)['terms'] ?? null)
                    @if ($priced)
                        <p><strong>@copy('pages.plan-changes.price-'.$period, ['amount' => $money($priced)])</strong></p>
                        <p class="text-fg-muted">{{ $priced['provider_size']['name'] ?? '' }} · {{ $sizes($priced) }}</p>
                    @endif
                    @foreach ($option['locations'] as $choice)
                        <div class="border-t border-line pt-3 mt-3">
                            <p><strong>{{ $choice['location']->name }}</strong>
                                @if (($terms['location']['id'] ?? null) === $choice['location']->id)<span class="tag">@copy('pages.plan-changes.current-location')</span>@endif</p>
                            @if ($choice['blocker'])
                                <p class="notice">{{ $choice['blocker'] }}</p>
                            @else
                                <p class="text-fg-muted">@copy('pages.plan-changes.method-'.$choice['method'])</p>
                                <form method="post" action="{{ $action }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                                    @csrf
                                    <input type="hidden" name="plan" value="{{ $plan->id }}">
                                    <input type="hidden" name="location" value="{{ $choice['location']->id }}">
                                    <label class="checkbox-label"><input type="checkbox" name="confirm" value="1" required> @copy('pages.plan-changes.confirm')</label>
                                    <button type="submit" class="button" :disabled="busy">@copy('pages.plan-changes.submit-location', ['plan' => $plan->name, 'location' => $choice['location']->name])</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endforeach
        </div>
    @endif
@endsection
