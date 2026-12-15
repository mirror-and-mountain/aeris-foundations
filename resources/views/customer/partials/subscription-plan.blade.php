@php($linkedPlan = $plan ?? null)
@if ($linkedPlan)
    @if ($link ?? false)<a href="{{ route('customer-plans.edit', $linkedPlan->id) }}">{{ $linkedPlan->name }}</a>@else {{ $linkedPlan->name }} @endif
    @if (($link ?? false) && $linkedPlan->archived_at)<span class="status">@copy('pages.customer-portals.subscriptions-plan-archived')</span>@endif
@else
    {{ $fallback ?? '—' }}
@endif
