@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.provider-sizes.title'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'provider-sizes'])
    <h2>@copy('pages.provider-sizes.title') @include('aeris::guides.trigger', ['guide' => 'workers.provider-sizes.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.provider-sizes.guide')])</h2>
    <p class="notice">@copy('pages.provider-sizes.inactive')</p>
    @php
        $inputSizes = old('sizes', $sizes);
        $inputSizes = is_array($inputSizes) ? array_values(array_filter($inputSizes, 'is_array')) : [];
        if (old('currency') !== null && old('currency') !== $instanceCurrency) {
            foreach ($inputSizes as &$size) {
                $size['monthly_cost'] = $size['monthly_price'] = $size['yearly_price'] = '';
            }
            unset($size);
        }
    @endphp
    <form class="card" method="post" action="{{ route('infrastructure.provider-sizes.update') }}" x-data="providerSizes(@js($inputSizes), @js($hostingSizes))">
        @csrf
        @method('PUT')
        <input type="hidden" name="catalog_ready" value="" :value="1">
        <input type="hidden" name="version" value="{{ old('version', $catalog->version) }}">
        <input type="hidden" name="currency" value="{{ $instanceCurrency }}">
        <p>@copy('pages.provider-sizes.currency'): {{ $instanceCurrency }}</p>
        <p id="provider-currency-help" class="muted">@copy('pages.provider-sizes.currency-help')</p>
        @if ($catalog->currency !== null && $catalog->currency !== $instanceCurrency)
            <p class="notice">@copy('pages.provider-sizes.previous-currency', ['currency' => $catalog->currency])</p>
        @endif
        <label class="checkbox-label"><input type="checkbox" name="repriced" value="1" @checked(old('repriced'))> @copy('pages.provider-sizes.reprice')</label>
        <template x-for="(size, index) in sizes" :key="index">
            <section class="form-section border-t border-line pt-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 x-text="size.name || @js(\MM\Aeris\Support\Copy::text('pages.provider-sizes.new-size'))"></h3>
                    <button type="button" class="button button-secondary" x-on:click="sizes.splice(index, 1)">@copy('pages.provider-sizes.remove')</button>
                </div>
                <input type="hidden" :name="'sizes[' + index + '][id]'" x-model="size.id">
                <div class="form-grid">
                    <label>@copy('pages.provider-sizes.provider')<input :name="'sizes[' + index + '][provider]'" x-model="size.provider" maxlength="100" required></label>
                    <label>@copy('pages.provider-sizes.name')<input :name="'sizes[' + index + '][name]'" x-model="size.name" maxlength="100" required></label>
                    <label class="form-grid-full">@copy('pages.provider-sizes.package')<input :name="'sizes[' + index + '][package_id]'" x-model="size.package_id" maxlength="100"><span class="field-help">@copy('pages.provider-sizes.package-help')</span></label>
                    @foreach (['memory_gb' => 'memory', 'cpu_cores' => 'cpu', 'storage_gb' => 'storage'] as $field => $label)
                        <label>@copy('pages.provider-sizes.'.$label)<input type="number" :name="'sizes[' + index + '][{{ $field }}]'" x-model="size.{{ $field }}" min="1" max="1000000" required></label>
                    @endforeach
                    <label>@copy('pages.provider-sizes.usage')<select :name="'sizes[' + index + '][usage]'" x-model="size.usage" required>
                        <option value="shared">@copy('pages.provider-sizes.shared')</option>
                        <option value="dedicated-site">@copy('pages.provider-sizes.site')</option>
                        <option value="dedicated-organization">@copy('pages.provider-sizes.organization')</option>
                    </select></label>
                    <label>@copy('pages.provider-sizes.max-environments')<input type="number" :name="'sizes[' + index + '][max_environments]'" x-model="size.max_environments" min="1" max="1000000" required></label>
                    @foreach (['monthly_cost' => 'monthly-cost', 'monthly_price' => 'monthly-price', 'yearly_price' => 'yearly-price'] as $field => $label)
                        <label>@copy('pages.provider-sizes.'.$label)<input type="number" :name="'sizes[' + index + '][{{ $field }}]'" x-model="size.{{ $field }}" min="{{ $field === 'monthly_cost' ? 0 : 1 }}" max="1000000000" @required($field === 'monthly_cost')></label>
                    @endforeach
                </div>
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
                <details>
                    <summary>@copy('pages.provider-sizes.hosting-size-limits')</summary>
                    <p class="field-help">@copy('pages.provider-sizes.hosting-size-limits-help')</p>
                    @foreach (['development', 'staging', 'production'] as $environment)
                        <fieldset>
                            <legend>{{ \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$environment) }}</legend>
                            <div class="form-grid">
                                <template x-for="hostingSize in hostingSizes.{{ $environment }}" :key="hostingSize.id">
                                    <label><span x-text="hostingSize.name"></span>
                                        <input type="number" :name="'sizes[' + index + '][hosting_size_limits][{{ $environment }}][' + hostingSize.id + ']'" x-model="size.hosting_size_limits.{{ $environment }}[hostingSize.id]" min="0" max="1000000" required>
                                    </label>
                                </template>
                            </div>
                        </fieldset>
                    @endforeach
                    <p class="field-help">@copy('pages.provider-sizes.hosting-size-policy-help')</p>
                    <pre class="overflow-x-auto whitespace-pre-wrap [overflow-wrap:anywhere]" x-text="policy(size)"></pre>
                </details>
            </section>
        </template>
        <div class="form-actions">
            <button type="button" class="button button-secondary" x-on:click="add()">@copy('pages.provider-sizes.add')</button>
            <button type="submit">@copy('pages.provider-sizes.save')</button>
        </div>
    </form>
@endsection
