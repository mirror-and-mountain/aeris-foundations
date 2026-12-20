@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.infrastructure.sizes'))

@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'sizes'])
    <h2>@copy('pages.infrastructure.sizes') @include('aeris::guides.trigger', ['guide' => 'workers.sizes.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.infrastructure.sizes-guide')])</h2>
    <p>@copy('pages.infrastructure.storage-help')</p>
    <section class="card">
        <h3>@copy('pages.infrastructure.headroom-title')</h3>
        <p>@copy('pages.infrastructure.headroom-help')</p>
        <p>@copy('pages.infrastructure.headroom-last-checked')</p>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr>
                    <th scope="col">@copy('pages.infrastructure.workers')</th>
                    <th scope="col">@copy('pages.infrastructure.headroom-capacity')</th>
                    <th scope="col">@copy('pages.infrastructure.headroom-required')</th>
                    <th scope="col">@copy('pages.infrastructure.headroom-budget')</th>
                    <th scope="col">@copy('pages.infrastructure.headroom-remaining')</th>
                    <th scope="col">@copy('pages.workers.index.th-last-checked')</th>
                </tr></thead>
                <tbody>
                    @forelse ($workers as $worker)
                        @php($capacity = $worker->resource_status)
                        <tr>
                            <th scope="row"><a href="{{ route('workers.show', $worker) }}">{{ $worker->name }}</a></th>
                            @foreach (['capacity', 'overhead', 'budget', 'remaining'] as $field)
                                <td>
                                    @if (is_array($capacity) && isset($capacity[$field]['cpu_millis'], $capacity[$field]['memory_mb']) && ($field === 'capacity' || $field === 'overhead' || ($capacity['configured'] ?? false)))
                                        {{ $capacity[$field]['cpu_millis'] }}m / {{ $capacity[$field]['memory_mb'] }} MiB
                                    @else
                                        @copy('pages.infrastructure.headroom-unknown')
                                    @endif
                                </td>
                            @endforeach
                            <td>@include('aeris::workers.time', ['at' => $worker->checked_at])</td>
                        </tr>
                    @empty
                        <tr><td colspan="6">@copy('pages.infrastructure.headroom-empty')</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    @php($estimateWorkers = $workers->mapWithKeys(fn ($worker) => [$worker->id => is_array($worker->resource_status) ? array_intersect_key($worker->resource_status, array_flip(['configured', 'budget', 'disk_quota_supported', 'disk_budget_mb', 'environment_limit_supported', 'max_environments', 'environment_type_limits_supported', 'environment_type_limits'])) : null]))
    @php($serviceLabels = collect(['wordpress', 'database', 'setup', 'ssh', 'dev_tools', 'editor', 'test_db'])->mapWithKeys(fn ($service) => [$service => \MM\Aeris\Support\Copy::text('forms.sites.resource-plan.services.'.$service)]))
    <form class="card" method="post" action="{{ route('infrastructure.sizes.update') }}"
        x-data="environmentSizeCatalog(@js(old('sizes', $sizes)), @js($estimateWorkers), @js([
            'select-worker' => \MM\Aeris\Support\Copy::text('pages.infrastructure.estimate-select'),
            'unverified' => \MM\Aeris\Support\Copy::text('pages.infrastructure.estimate-unverified'),
            'quota-unavailable' => \MM\Aeris\Support\Copy::text('pages.infrastructure.estimate-quota-unavailable'),
        ]), @js($allocationDefaults))">
        @csrf
        @method('PUT')
        <label for="estimate-worker">@copy('pages.infrastructure.estimate-worker')</label>
        <select id="estimate-worker" x-model="referenceWorker">
            <option value="">@copy('pages.infrastructure.estimate-select')</option>
            @foreach ($workers as $worker)
                <option value="{{ $worker->id }}">{{ $worker->name }}</option>
            @endforeach
        </select>
        <p class="muted">@copy('pages.infrastructure.estimate-help')</p>
        @foreach (\MM\Aeris\Sites\Services\ResourcePlans::ENVIRONMENTS as $environment)
            <fieldset>
                <legend>{{ \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$environment) }}</legend>
                <div class="table-scroll">
                    <table class="data-table">
                        <thead><tr>
                            <th scope="col">@copy('pages.infrastructure.name')</th>
                            <th scope="col">@copy('pages.infrastructure.cpu')</th>
                            <th scope="col">@copy('pages.infrastructure.memory')</th>
                            <th scope="col">@copy('pages.infrastructure.storage')</th>
                            <th scope="col">@copy('pages.infrastructure.allocation-heading')</th>
                            <th scope="col">@copy('pages.infrastructure.estimate-heading')</th>
                            <th scope="col"><span class="sr-only">@copy('pages.infrastructure.remove')</span></th>
                        </tr></thead>
                        <tbody>
                            <template x-for="(size, index) in sizes.{{ $environment }}" :key="size.id">
                                <tr>
                                    <td><input type="hidden" :name="'sizes[{{ $environment }}][' + index + '][id]'" x-model="size.id">
                                        <input :name="'sizes[{{ $environment }}][' + index + '][name]'" x-model="size.name" aria-label="@copy('pages.infrastructure.name')" maxlength="80" required></td>
                                    <td><input type="number" :name="'sizes[{{ $environment }}][' + index + '][cpu_millis]'" x-model.number="size.cpu_millis" :readonly="size.customAllocation" aria-label="@copy('pages.infrastructure.cpu')" min="{{ $environment === 'development' ? 70 : 40 }}" max="1000000" required></td>
                                    <td><input type="number" :name="'sizes[{{ $environment }}][' + index + '][memory_mb]'" x-model.number="size.memory_mb" :readonly="size.customAllocation" aria-label="@copy('pages.infrastructure.memory')" min="{{ $environment === 'development' ? 112 : 64 }}" max="1048576" required></td>
                                    <td><input type="number" :name="'sizes[{{ $environment }}][' + index + '][disk_mb]'" x-model.number="size.disk_mb" aria-label="@copy('pages.infrastructure.storage')" min="0" max="1048576" required></td>
                                    <td>
                                        <details>
                                            <summary>@copy('pages.infrastructure.allocation-heading')</summary>
                                            <label class="checkbox-label"><input type="checkbox" x-model="size.customAllocation" x-on:change="toggleCustom(size, '{{ $environment }}')"> @copy('pages.infrastructure.allocation-custom')</label>
                                            <p class="notice" x-show="size.customError" x-cloak>@copy('pages.infrastructure.allocation-save-first')</p>
                                            <p class="field-help">@copy('pages.infrastructure.allocation-help')</p>
                                            <div x-show="size.customAllocation">
                                                <template x-for="service in services('{{ $environment }}')" :key="service">
                                                    <div>
                                                        <strong x-text="@js($serviceLabels)[service]"></strong>
                                                        <label>@copy('pages.infrastructure.cpu')
                                                            <input type="number" :name="'sizes[{{ $environment }}][' + index + '][allocation][' + service + '][cpu_millis]'" x-model.number="size.allocation[service].cpu_millis" x-on:input="updateTotals(size, '{{ $environment }}')" :disabled="!size.customAllocation" min="10" max="1000000" required>
                                                        </label>
                                                        <label>@copy('pages.infrastructure.memory')
                                                            <input type="number" :name="'sizes[{{ $environment }}][' + index + '][allocation][' + service + '][memory_mb]'" x-model.number="size.allocation[service].memory_mb" x-on:input="updateTotals(size, '{{ $environment }}')" :disabled="!size.customAllocation" min="16" max="1048576" required>
                                                        </label>
                                                    </div>
                                                </template>
                                            </div>
                                        </details>
                                    </td>
                                    <td x-text="estimate(size, '{{ $environment }}')"></td>
                                    <td><button type="button" class="button button-secondary" x-on:click="sizes.{{ $environment }}.splice(index, 1)" :disabled="sizes.{{ $environment }}.length === 1">@copy('pages.infrastructure.remove')</button></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                <button type="button" class="button button-secondary" x-on:click="add('{{ $environment }}')">@copy('pages.infrastructure.add')</button>
            </fieldset>
        @endforeach
        <button class="button" type="submit">@copy('pages.infrastructure.save')</button>
    </form>
@endsection
