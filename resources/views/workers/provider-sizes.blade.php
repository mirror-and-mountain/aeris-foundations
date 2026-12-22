@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.provider-sizes.title'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'provider-sizes'])
    <h2>@copy('pages.provider-sizes.title') @include('aeris::guides.trigger', ['guide' => 'workers.provider-sizes.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.provider-sizes.guide')])</h2>
    <p>@copy('pages.provider-sizes.intro')</p>
    <p class="notice">@copy('pages.provider-sizes.applies-to-new')</p>
    @php
        $inputSizes = old('sizes', $sizes);
        $inputSizes = is_array($inputSizes) ? array_values(array_filter($inputSizes, 'is_array')) : [];
    @endphp
    <form class="card" method="post" action="{{ route('infrastructure.provider-sizes.update') }}" x-data="providerSizes(@js($inputSizes), @js($hostingSizes))">
        @csrf
        @method('PUT')
        <input type="hidden" name="catalog_ready" value="" :value="1">
        <input type="hidden" name="version" value="{{ old('version', $catalog->version) }}">
        <template x-for="(size, index) in sizes" :key="index">
            <section class="form-section border-t border-line pt-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 x-text="size.name || @js(\MM\Aeris\Support\Copy::text('pages.provider-sizes.new-size'))"></h3>
                    <button type="button" class="button button-secondary" x-on:click="sizes.splice(index, 1)">@copy('pages.provider-sizes.remove')</button>
                </div>
                <input type="hidden" :name="'sizes[' + index + '][id]'" x-model="size.id">
                <h4>@copy('pages.provider-sizes.machine-heading')</h4>
                <p class="field-help">@copy('pages.provider-sizes.machine-help')</p>
                <div class="form-grid">
                    <label>@copy('pages.provider-sizes.provider')<input :name="'sizes[' + index + '][provider]'" x-model="size.provider" maxlength="100" required></label>
                    <label>@copy('pages.provider-sizes.name')<input :name="'sizes[' + index + '][name]'" x-model="size.name" maxlength="100" required></label>
                    <label>@copy('pages.provider-sizes.usage')<select :name="'sizes[' + index + '][usage]'" x-model="size.usage" required>
                        @foreach (\MM\Aeris\Workers\Models\WorkerPool::MODES as $mode)
                            <option value="{{ $mode }}">@copy('pages.worker-pools.modes.'.$mode)</option>
                        @endforeach
                    </select></label>
                    <label class="form-grid-full">@copy('pages.provider-sizes.package')<input :name="'sizes[' + index + '][package_id]'" x-model="size.package_id" maxlength="100"><span class="field-help">@copy('pages.provider-sizes.package-help')</span></label>
                    @foreach (['cpu_cores' => 'cpu', 'memory_gb' => 'memory', 'storage_gb' => 'storage'] as $field => $label)
                        <label>@copy('pages.provider-sizes.'.$label)<input type="number" :name="'sizes[' + index + '][{{ $field }}]'" x-model="size.{{ $field }}" min="1" max="1000000" required></label>
                    @endforeach
                </div>
                <h4>@copy('pages.provider-sizes.capacity-heading')</h4>
                <p class="field-help">@copy('pages.provider-sizes.capacity-help')</p>
                <template x-if="usable(size)">
                    <div>
                        <p><strong>@copy('pages.provider-sizes.capacity-usable'):</strong>
                            <span x-text="usable(size).cpu_millis"></span> mCPU ·
                            <span x-text="usable(size).memory_mb"></span> MiB
                        </p>
                        <div class="table-scroll">
                            <table>
                                <caption class="sr-only">@copy('pages.provider-sizes.capacity-estimate')</caption>
                                <thead><tr><th scope="col">@copy('pages.provider-sizes.capacity-environment')</th><th scope="col">@copy('pages.provider-sizes.capacity-estimate')</th></tr></thead>
                                <tbody>
                                    @foreach (['development', 'staging', 'production'] as $environment)
                                        <tr>
                                            <th scope="row">{{ \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$environment) }}</th>
                                            <td>
                                                <template x-for="(hostingSize, sizeIndex) in hostingSizes.{{ $environment }}" :key="hostingSize.id">
                                                    <span><span x-text="hostingSize.name + ': ' + fits(size, hostingSize)"></span><span x-show="sizeIndex < hostingSizes.{{ $environment }}.length - 1"> · </span></span>
                                                </template>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
                <p class="muted" x-show="!usable(size)">@copy('pages.provider-sizes.capacity-pending')</p>
                <details>
                    <summary>@copy('pages.provider-sizes.type-limits')</summary>
                    <p class="field-help">@copy('pages.provider-sizes.type-limits-help')</p>
                    <div class="form-grid">
                        @foreach (['development', 'staging', 'production'] as $environment)
                            <label>{{ \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$environment) }}
                                <input type="number" :name="'sizes[' + index + '][max_{{ $environment }}_environments]'" x-model="size.max_{{ $environment }}_environments" min="0" max="1000000" required>
                            </label>
                        @endforeach
                    </div>
                </details>
            </section>
        </template>
        <div class="form-actions">
            <button type="button" class="button button-secondary" x-on:click="add()">@copy('pages.provider-sizes.add')</button>
            <button type="submit">@copy('pages.provider-sizes.save')</button>
        </div>
    </form>
@endsection
