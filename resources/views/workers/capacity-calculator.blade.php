@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.infrastructure.calculator.title'))

@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'calculator'])
    <h2>@copy('pages.infrastructure.calculator.title')</h2>
    @php($environmentLabels = collect(['production', 'staging', 'development'])->mapWithKeys(fn ($environment) => [$environment => \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$environment)]))
    <div x-data="Object.assign(capacityCalculator(@js($sizes)), { environmentLabels: @js($environmentLabels) })">
        <section class="card">
            <div class="form-grid">
                <label for="calculator-mode">@copy('pages.infrastructure.calculator.mode')
                    <select id="calculator-mode" x-model="mode">
                        <option value="dedicated">@copy('pages.infrastructure.calculator.dedicated')</option>
                        <option value="shared">@copy('pages.infrastructure.calculator.shared')</option>
                    </select>
                </label>
                <label for="calculator-plans" x-show="mode === 'shared'" x-cloak>@copy('pages.infrastructure.calculator.plans')
                    <input id="calculator-plans" type="number" x-model.number="plans" min="1" max="1000" step="1" aria-describedby="calculator-plans-help">
                </label>
            </div>
            <p id="calculator-plans-help" class="field-help" x-show="mode === 'shared'" x-cloak>@copy('pages.infrastructure.calculator.plans-help')</p>
            <fieldset>
                <legend>@copy('pages.infrastructure.calculator.environments')</legend>
                <div class="form-grid">
                    @foreach (['production', 'staging', 'development'] as $environment)
                        <label for="calculator-{{ $environment }}">{{ \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$environment) }}
                            <select id="calculator-{{ $environment }}" x-model="selections.{{ $environment }}">
                                <option value="">@copy('pages.infrastructure.calculator.none')</option>
                                @foreach ($sizes[$environment] as $size)
                                    <option value="{{ $size['id'] }}">{{ $size['name'] }} ({{ $size['cpu_millis'] }}m / {{ $size['memory_mb'] }} MiB)</option>
                                @endforeach
                            </select>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <label><input type="checkbox" x-model="portal"> @copy('pages.infrastructure.calculator.portal')</label>
            <p class="field-help">@copy('pages.infrastructure.calculator.portal-help')</p>
        </section>
        <section class="card" aria-live="polite">
            <p x-show="!result">@copy('pages.infrastructure.calculator.select')</p>
            <div x-show="result" x-cloak>
                <h3>@copy('pages.infrastructure.calculator.machine')</h3>
                <p><strong><span x-text="result?.machine.cpu_cores"></span> @copy('pages.infrastructure.calculator.cores') /
                    <span x-text="result?.machine.memory_gb"></span> @copy('pages.infrastructure.calculator.gib')</strong></p>
                <p class="field-help">@copy('pages.infrastructure.calculator.machine-help')</p>
                <h3>@copy('pages.infrastructure.calculator.budget')</h3>
                <p>@copy('pages.infrastructure.calculator.cpu'): <strong><span x-text="result?.budget.cpu_millis"></span>m</strong> ·
                    @copy('pages.infrastructure.calculator.memory'): <strong><span x-text="result?.budget.memory_mb"></span> MiB</strong></p>
                <p>@copy('pages.infrastructure.calculator.demand'):
                    <span x-text="result?.demand.cpu_millis"></span>m / <span x-text="result?.demand.memory_mb"></span> MiB</p>
                <template x-if="result?.application.length">
                    <div>
                        <h3>@copy('forms.sites.resource-plan.application-runtime')</h3>
                        <ul>
                            <template x-for="entry in result.application" :key="entry.environment">
                                <li><span x-text="environmentLabels[entry.environment] + ' — ' + entry.name + ': '"></span>
                                    <strong><span x-text="entry.cpu_millis"></span>m / <span x-text="entry.memory_mb"></span> MiB</strong></li>
                            </template>
                        </ul>
                        <p class="field-help">@copy('forms.sites.resource-plan.application-runtime-help')</p>
                    </div>
                </template>
                <p class="field-help">@copy('pages.infrastructure.calculator.configure')</p>
                <p class="field-help">@copy('pages.infrastructure.calculator.comparison')</p>
            </div>
            <p class="field-help">@copy('pages.infrastructure.calculator.headroom')</p>
            <p class="field-help">@copy('pages.infrastructure.calculator.storage')</p>
        </section>
    </div>
@endsection
