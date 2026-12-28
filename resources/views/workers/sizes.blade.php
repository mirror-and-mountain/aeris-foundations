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
    @php($estimateWorkers = $workers->mapWithKeys(fn ($worker) => [$worker->id => is_array($worker->resource_status) ? array_intersect_key($worker->resource_status, array_flip(['configured', 'budget', 'disk_quota_supported', 'disk_budget_mb', 'environment_limit_supported', 'max_environments', 'environment_type_limits_supported', 'environment_type_limits', 'new_environment_overhead'])) : null]))
    @php($serviceLabels = collect(['app', 'database', 'setup', 'ssh', 'editor', 'test_db'])->mapWithKeys(fn ($service) => [$service => \MM\Aeris\Support\Copy::text('forms.sites.resource-plan.services.'.$service)]))
    <form class="card" method="post" action="{{ route('infrastructure.sizes.update') }}"
        x-data="environmentSizeCatalog(@js(old('sizes', $sizes)), @js($estimateWorkers), @js([
            'select-worker' => \MM\Aeris\Support\Copy::text('pages.infrastructure.estimate-select'),
            'unverified' => \MM\Aeris\Support\Copy::text('pages.infrastructure.estimate-unverified'),
            'quota-unavailable' => \MM\Aeris\Support\Copy::text('pages.infrastructure.estimate-quota-unavailable'),
            'overhead-unknown' => \MM\Aeris\Support\Copy::text('pages.infrastructure.estimate-overhead-unknown'),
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
        <p class="muted">@copy('pages.infrastructure.allocation-totals-help')</p>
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
                                    <td><input type="hidden" :name="'sizes[{{ $environment }}][' + index + '][cpu_millis]'" :value="size.cpu_millis">
                                        <span x-text="size.cpu_millis"></span></td>
                                    <td><input type="hidden" :name="'sizes[{{ $environment }}][' + index + '][memory_mb]'" :value="size.memory_mb">
                                        <span x-text="size.memory_mb"></span></td>
                                    <td><input type="number" :name="'sizes[{{ $environment }}][' + index + '][disk_mb]'" x-model.number="size.disk_mb" aria-label="@copy('pages.infrastructure.storage')" min="0" max="1048576" required></td>
                                    <td>
                                        <template x-for="service in services('{{ $environment }}')" :key="service">
                                            <span>
                                                <input type="hidden" :name="'sizes[{{ $environment }}][' + index + '][allocation][' + service + '][cpu_millis]'" :value="size.allocation[service].cpu_millis">
                                                <input type="hidden" :name="'sizes[{{ $environment }}][' + index + '][allocation][' + service + '][memory_mb]'" :value="size.allocation[service].memory_mb">
                                            </span>
                                        </template>
                                        <button type="button" class="button button-secondary"
                                            :aria-label="@js(\MM\Aeris\Support\Copy::text('pages.infrastructure.allocation-configure-label', ['name' => '__NAME__'])).replace('__NAME__', size.name || @js(\MM\Aeris\Support\Copy::text('pages.infrastructure.allocation-unnamed')))"
                                            x-on:click="configure(size, '{{ $environment }}'); $refs.configureSize.showModal()">@copy('pages.infrastructure.allocation-configure')</button>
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
        <x-aeris::modal class="dialog-md" x-ref="configureSize" aria-labelledby="configure-size-heading" x-on:close="configuring = null"
            x-on:keydown.enter="if ($event.target.tagName === 'INPUT') { $event.preventDefault(); if (saveConfiguration()) $refs.configureSize.close() }">
            <div class="dialog-header">
                <h3 id="configure-size-heading">@copy('pages.infrastructure.allocation-dialog-title')<template x-if="configuring">
                    <span x-text="': ' + (configuring.size.name || @js(\MM\Aeris\Support\Copy::text('pages.infrastructure.allocation-unnamed')))"></span></template></h3>
                <button type="button" class="dialog-close" aria-label="@copy('pages.infrastructure.allocation-close')" x-on:click="$refs.configureSize.close()">×</button>
            </div>
            <p class="field-help">@copy('pages.infrastructure.allocation-help')</p>
            <template x-if="configuring">
                <div class="table-scroll">
                    <table class="data-table">
                        <thead><tr>
                            <th scope="col">@copy('pages.infrastructure.allocation-container')</th>
                            <th scope="col">@copy('pages.infrastructure.cpu')</th>
                            <th scope="col">@copy('pages.infrastructure.memory')</th>
                        </tr></thead>
                        <tbody>
                            <template x-for="service in services(configuring.environment)" :key="service">
                                <tr>
                                    <th scope="row" x-text="@js($serviceLabels)[service]"></th>
                                    <td><input type="number" x-model.number="configuring.allocation[service].cpu_millis" :aria-label="@js($serviceLabels)[service] + ' ' + @js(\MM\Aeris\Support\Copy::text('pages.infrastructure.cpu'))" min="10" max="1000000"></td>
                                    <td><input type="number" x-model.number="configuring.allocation[service].memory_mb" :aria-label="@js($serviceLabels)[service] + ' ' + @js(\MM\Aeris\Support\Copy::text('pages.infrastructure.memory'))" min="16" max="1048576"></td>
                                </tr>
                            </template>
                        </tbody>
                        <tfoot><tr>
                            <th scope="row">@copy('pages.infrastructure.allocation-total')</th>
                            <td x-text="configuringTotals.cpu_millis"></td>
                            <td x-text="configuringTotals.memory_mb"></td>
                        </tr></tfoot>
                    </table>
                </div>
            </template>
            <p class="notice" x-show="configuring && !configuringValid" x-cloak>@copy('pages.infrastructure.allocation-input-invalid')</p>
            <p class="field-help" x-show="configuringValid && configuringApplicationRuntime" x-cloak>
                <strong>@copy('forms.sites.resource-plan.application-runtime'):</strong>
                <span x-text="configuringApplicationRuntime?.cpu_millis"></span> millicores /
                <span x-text="configuringApplicationRuntime?.memory_mb"></span> MiB.
                @copy('forms.sites.resource-plan.application-runtime-help')
            </p>
            <p class="muted">@copy('pages.infrastructure.allocation-saved-later')</p>
            <div class="dialog-actions">
                <button type="button" class="button-secondary" x-on:click="$refs.configureSize.close()">@copy('pages.infrastructure.allocation-cancel')</button>
                <button type="button" :disabled="!configuringValid" x-on:click="if (saveConfiguration()) $refs.configureSize.close()">@copy('pages.infrastructure.allocation-apply')</button>
            </div>
        </x-aeris::modal>
        <button class="button" type="submit">@copy('pages.infrastructure.save')</button>
    </form>
@endsection
