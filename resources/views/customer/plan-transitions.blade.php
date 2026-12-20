@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.services.plan-transitions.title'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('customer-plans.index', $serviceType->id) }}">{{ $serviceType->plansTitle }}</a> / <span aria-current="page">@copy('pages.services.plan-transitions.title')</span></nav>
    <h1>@copy('pages.services.plan-transitions.title')</h1>
    <p>@copy('pages.services.plan-transitions.intro')</p>
    <p class="notice">@copy('pages.services.plan-transitions.inactive')</p>
    @php
        $inputTransitions = old('transitions', $transitions);
        $inputTransitions = is_array($inputTransitions) ? array_values(array_filter($inputTransitions, 'is_array')) : [];
    @endphp
    <form class="card" method="post" action="{{ route('customer-plans.transitions.update', $serviceType->id) }}"
        x-data="planTransitions(@js($inputTransitions))">
        @csrf
        @method('PUT')
        <input type="hidden" name="catalog_ready" value="" :value="1">
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr>
                    <th scope="col">@copy('pages.services.plan-transitions.from')</th>
                    <th scope="col">@copy('pages.services.plan-transitions.to')</th>
                    <th scope="col">@copy('pages.services.plan-transitions.timing')</th>
                    <th scope="col"><span class="sr-only">@copy('pages.services.plan-transitions.remove')</span></th>
                </tr></thead>
                <tbody>
                    <template x-for="(transition, index) in transitions" :key="index">
                        <tr>
                            <td><select :name="'transitions[' + index + '][from]'" x-model="transition.from" aria-label="@copy('pages.services.plan-transitions.from')" required>
                                <option value="">@copy('pages.services.plan-transitions.choose')</option>
                                @foreach ($plans as $plan)
                                    <option value="{{ $plan->id }}">{{ $plan->name }}@if ($plan->archived_at) — @copy('pages.services.plan-transitions.archived')@endif</option>
                                @endforeach
                            </select></td>
                            <td><select :name="'transitions[' + index + '][to]'" x-model="transition.to" aria-label="@copy('pages.services.plan-transitions.to')" required>
                                <option value="">@copy('pages.services.plan-transitions.choose')</option>
                                @foreach ($plans as $plan)
                                    <option value="{{ $plan->id }}">{{ $plan->name }}@if ($plan->archived_at) — @copy('pages.services.plan-transitions.archived')@endif</option>
                                @endforeach
                            </select></td>
                            <td><select :name="'transitions[' + index + '][timing]'" x-model="transition.timing" aria-label="@copy('pages.services.plan-transitions.timing')" required>
                                <option value="immediate">@copy('pages.services.plan-transitions.immediate')</option>
                                <option value="renewal">@copy('pages.services.plan-transitions.renewal')</option>
                            </select></td>
                            <td><button type="button" class="button button-secondary" x-on:click="transitions.splice(index, 1)">@copy('pages.services.plan-transitions.remove')</button></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="form-actions">
            <button type="button" class="button button-secondary" x-on:click="add()">@copy('pages.services.plan-transitions.add')</button>
            <button type="submit">@copy('pages.services.plan-transitions.save')</button>
        </div>
    </form>
@endsection
