<?php

namespace MM\Aeris\Features;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Organizations\Models\Organization;

class FeatureSettings
{
    /**
     * Select declarations for one scope without inheriting operator privileges.
     *
     * @param  Feature  $feature  Registered feature.
     * @param  Organization|null  $organization  Organization scope, or operator configuration.
     * @return array<string, Setting>
     */
    public function definitions(Feature $feature, ?Organization $organization = null): array
    {
        $definitions = [];
        foreach ($feature->settings as $setting) {
            if ($setting->scope === ($organization === null ? Scope::Operator : Scope::Organization)) {
                $definitions[$setting->key] = $setting;
            }
        }

        return $definitions;
    }

    /**
     * Resolve declared values; callers must authorize before displaying or using them.
     *
     * @param  Feature  $feature  Registered feature.
     * @param  Organization|null  $organization  Explicit scope.
     * @return array<string, mixed>
     */
    public function values(Feature $feature, ?Organization $organization = null): array
    {
        return $this->read($feature->id, $this->definitions($feature, $organization), $organization);
    }

    /**
     * Validate and atomically save only declared fields, preserving masked secrets.
     *
     * @param  Feature  $feature  Registered feature.
     * @param  Request  $request  Authorized request.
     * @param  Organization|null  $organization  Explicit scope.
     * @return void
     */
    public function save(Feature $feature, Request $request, ?Organization $organization = null): void
    {
        $this->write($feature->id, $this->definitions($feature, $organization), $request, $organization);
    }

    /**
     * Select a service type's operator settings keyed by field.
     *
     * @param  ServiceType  $type  Registered service type.
     * @return array<string, Setting>
     */
    public function serviceDefinitions(ServiceType $type): array
    {
        return collect($type->settings)->keyBy('key')->all();
    }

    /**
     * Resolve a service type's operator settings; callers must authorize before displaying them.
     *
     * @param  ServiceType  $type  Registered service type.
     * @return array<string, mixed>
     */
    public function serviceValues(ServiceType $type): array
    {
        return $this->read($this->serviceKey($type), $this->serviceDefinitions($type), null);
    }

    /**
     * Validate and atomically save a service type's operator settings.
     *
     * @param  ServiceType  $type  Registered service type.
     * @param  Request  $request  Authorized request.
     * @return void
     */
    public function saveService(ServiceType $type, Request $request): void
    {
        $this->write($this->serviceKey($type), $this->serviceDefinitions($type), $request, null);
    }

    /**
     * Merge saved values over declared defaults.
     *
     * @param  string  $storage  Configuration record identifier.
     * @param  array<string, Setting>  $definitions  Declared settings.
     * @param  Organization|null  $organization  Explicit scope.
     * @return array<string, mixed>
     */
    private function read(string $storage, array $definitions, ?Organization $organization): array
    {
        $saved = FeatureConfiguration::where('feature', $storage)
            ->where('scope_key', $this->scopeKey($organization))->first()?->settings ?? [];
        $values = [];
        foreach ($definitions as $key => $setting) {
            $values[$key] = array_key_exists($key, $saved) ? $saved[$key] : $setting->default;
        }

        return $values;
    }

    /**
     * Validate declared fields and save them in one locked transaction.
     *
     * @param  string  $storage  Configuration record identifier.
     * @param  array<string, Setting>  $definitions  Declared settings.
     * @param  Request  $request  Authorized request.
     * @param  Organization|null  $organization  Explicit scope.
     * @return void
     */
    private function write(string $storage, array $definitions, Request $request, ?Organization $organization): void
    {
        if ($definitions === []) {
            throw ValidationException::withMessages(['feature_settings' => 'This feature has no settings in the selected scope.']);
        }
        $rules = ['feature_settings' => ['required', 'array:'.implode(',', array_keys($definitions))]];
        $current = $this->read($storage, $definitions, $organization);
        foreach ($definitions as $key => $setting) {
            $rules['feature_settings.'.$key] = $setting->secret && blank($request->input('feature_settings.'.$key)) && filled($current[$key])
                ? ['nullable'] : ['nullable', match ($setting->type) {
                    'checkbox' => 'boolean', 'number' => 'numeric', default => 'string',
                }, ...$setting->rules];
            if ($setting->type === 'select') {
                $rules['feature_settings.'.$key][] = Rule::in(array_keys($setting->options));
            }
        }
        $data = $request->validate($rules)['feature_settings'];
        DB::transaction(function () use ($storage, $organization, $definitions, $data): void {
            $identity = ['feature' => $storage, 'scope_key' => $this->scopeKey($organization)];
            FeatureConfiguration::firstOrCreate($identity, ['organization_id' => $organization?->id, 'settings' => []]);
            $record = FeatureConfiguration::where($identity)->lockForUpdate()->firstOrFail();
            $values = $record->settings;
            foreach ($definitions as $key => $setting) {
                if (array_key_exists($key, $data) && ! ($setting->secret && blank($data[$key]))) {
                    $values[$key] = match ($setting->type) {
                        'checkbox' => (bool) $data[$key],
                        'number' => (int) $data[$key],
                        default => $data[$key],
                    };
                }
            }
            $record->settings = $values;
            $record->saveOrFail();
        });
    }

    /**
     * Store service settings apart from features; the colon cannot occur in feature identifiers.
     *
     * @param  ServiceType  $type  Registered service type.
     * @return string
     */
    private function serviceKey(ServiceType $type): string
    {
        return 'service:'.$type->id;
    }

    /**
     * Build a unique scope key, including the singleton operator scope.
     *
     * @param  Organization|null  $organization  Explicit scope.
     * @return string
     */
    private function scopeKey(?Organization $organization): string
    {
        return $organization === null ? 'operator' : 'organization:'.$organization->id;
    }
}
