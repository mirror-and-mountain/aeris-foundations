<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;

class EnvironmentSizes
{
    /**
     * Return the operator's catalog or the recommended defaults.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function current(): array
    {
        return PortalSetting::current()->environment_sizes ?? self::defaults();
    }

    /**
     * Build default totals from the existing recommended service limits.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function defaults(): array
    {
        $catalog = [];
        foreach (ResourcePlans::ENVIRONMENTS as $environment) {
            foreach (['basic' => 'lightweight', 'standard' => 'standard', 'advanced' => 'expanded'] as $name => $profile) {
                $allocation = ResourceAllocations::profiles($environment)[$profile];
                $cpu = $memory = 0;
                foreach ($allocation as $service => $limits) {
                    if ($service !== 'disk_mb') {
                        $cpu += $limits['cpu_millis'];
                        $memory += $limits['memory_mb'];
                    }
                }
                $catalog[$environment][] = [
                    'id' => $name, 'name' => ucfirst($name),
                    'cpu_millis' => $cpu, 'memory_mb' => $memory, 'disk_mb' => 0,
                ];
            }
        }

        return $catalog;
    }

    /**
     * Validate and normalize all operator-defined sizes.
     *
     * @param  mixed  $input  Submitted catalog.
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function validate(mixed $input): array
    {
        $rules = [
            'sizes' => ['required', 'array:development,staging,production'],
        ];
        foreach (ResourcePlans::ENVIRONMENTS as $environment) {
            $services = count(array_filter(ResourceAllocations::defaults($environment),
                fn ($limits, $service) => $service !== 'disk_mb' && $limits['cpu_millis'] > 0, ARRAY_FILTER_USE_BOTH));
            $rules["sizes.$environment"] = ['required', 'array', 'min:1', 'max:50'];
            $rules["sizes.$environment.*"] = ['required', 'array:id,name,cpu_millis,memory_mb,disk_mb,allocation'];
            $rules["sizes.$environment.*.id"] = ['required', 'string', 'alpha_dash:ascii', 'max:64', 'distinct'];
            $rules["sizes.$environment.*.name"] = ['required', 'string', 'max:80', 'distinct'];
            $rules["sizes.$environment.*.cpu_millis"] = ['required', 'integer', 'between:'.($services * ResourceAllocations::MINIMUM_LIMITS['cpu_millis']).',1000000'];
            $rules["sizes.$environment.*.memory_mb"] = ['required', 'integer', 'between:'.($services * ResourceAllocations::MINIMUM_LIMITS['memory_mb']).',1048576'];
            $rules["sizes.$environment.*.disk_mb"] = ['required', 'integer', 'between:0,1048576'];
            $rules["sizes.$environment.*.allocation"] = ['sometimes', 'array'];
        }
        $data = Validator::make(['sizes' => $input], $rules)->validate()['sizes'];
        foreach ($data as $environment => &$rows) {
            $rows = array_values($rows);
            foreach ($rows as $index => &$row) {
                foreach (['cpu_millis', 'memory_mb', 'disk_mb'] as $field) {
                    $row[$field] = (int) $row[$field];
                }
                if (array_key_exists('allocation', $row)) {
                    $defaults = ResourceAllocations::defaults($environment);
                    $services = array_diff(array_keys($defaults), ['disk_mb']);
                    $rules = ['allocation' => ['required', 'array:'.implode(',', $services).',disk_mb'],
                        'allocation.disk_mb' => ['sometimes', 'integer', 'in:'.$row['disk_mb']]];
                    foreach ($services as $service) {
                        $unused = $defaults[$service]['cpu_millis'] === 0;
                        $rules["allocation.$service"] = [$unused ? 'sometimes' : 'required', 'array:cpu_millis,memory_mb'];
                        $rules["allocation.$service.cpu_millis"] = [$unused ? 'required_with:allocation.'.$service : 'required',
                            'integer', $unused ? 'in:0' : 'between:10,1000000'];
                        $rules["allocation.$service.memory_mb"] = [$unused ? 'required_with:allocation.'.$service : 'required',
                            'integer', $unused ? 'in:0' : 'between:16,1048576'];
                    }
                    $custom = Validator::make(['allocation' => $row['allocation']], $rules)->validate()['allocation'];
                    $allocation = ['disk_mb' => $row['disk_mb']];
                    foreach ($services as $service) {
                        $allocation[$service] = $defaults[$service]['cpu_millis'] === 0
                            ? ['cpu_millis' => 0, 'memory_mb' => 0]
                            : ['cpu_millis' => (int) $custom[$service]['cpu_millis'], 'memory_mb' => (int) $custom[$service]['memory_mb']];
                    }
                    $total = ResourcePlans::total([$allocation]);
                    if ($total['cpu_millis'] !== $row['cpu_millis'] || $total['memory_mb'] !== $row['memory_mb']) {
                        throw ValidationException::withMessages(["sizes.$environment.$index.allocation" => Copy::text('pages.infrastructure.allocation-total-mismatch')]);
                    }
                    $row['allocation'] = $allocation;
                }
            }
            unset($row);
        }
        unset($rows);

        return $data;
    }

    /**
     * Translate a size into exact per-service worker limits.
     *
     * @param  array<string, mixed>  $size  Validated size.
     * @param  string  $environment  Environment type.
     * @return array<string, mixed>
     */
    public static function allocation(array $size, string $environment): array
    {
        if (array_key_exists('allocation', $size)) {
            $allocation = $size['allocation'];
            if (! ResourcePlans::valid([$environment => $allocation])
                || ResourcePlans::total([$allocation]) !== [
                    'cpu_millis' => $size['cpu_millis'], 'memory_mb' => $size['memory_mb'], 'disk_mb' => $size['disk_mb'],
                ]) {
                throw ValidationException::withMessages(['size' => Copy::text('pages.infrastructure.allocation-invalid')]);
            }

            return $allocation;
        }
        foreach (ResourceAllocations::profiles($environment) as $recommended) {
            $totals = ResourcePlans::total([$recommended]);
            if ($totals['cpu_millis'] === $size['cpu_millis'] && $totals['memory_mb'] === $size['memory_mb']) {
                $recommended['disk_mb'] = $size['disk_mb'];

                return $recommended;
            }
        }
        // Preserve the allocations of saved catalogs created before the SSH suggestion changed.
        if ($environment === 'development') {
            $previous = ResourceAllocations::profiles($environment)['lightweight'];
            $previous['ssh']['memory_mb'] = 256;
            $totals = ResourcePlans::total([$previous]);
            if ($totals['cpu_millis'] === $size['cpu_millis'] && $totals['memory_mb'] === $size['memory_mb']) {
                $previous['disk_mb'] = $size['disk_mb'];

                return $previous;
            }
        }
        $allocation = ResourceAllocations::defaults($environment);
        foreach (ResourceAllocations::MINIMUM_LIMITS as $unit => $minimum) {
            $active = array_filter($allocation, fn ($limits, $service) => $service !== 'disk_mb' && $limits[$unit] > 0, ARRAY_FILTER_USE_BOTH);
            $remaining = $size[$unit] - $minimum * count($active);
            $weight = array_sum(array_column($active, $unit));
            $remainders = [];
            $assigned = 0;
            foreach ($active as $service => $limits) {
                $share = intdiv($remaining * $limits[$unit], $weight);
                $allocation[$service][$unit] = $minimum + $share;
                $assigned += $share;
                $remainders[$service] = ($remaining * $limits[$unit]) % $weight;
            }
            arsort($remainders);
            foreach (array_keys($remainders) as $service) {
                if ($assigned === $remaining) {
                    break;
                }
                $allocation[$service][$unit]++;
                $assigned++;
            }
        }
        $allocation['disk_mb'] = $size['disk_mb'];

        return $allocation;
    }

    /**
     * Find a current size by its identifier.
     *
     * @param  string  $environment  Environment type.
     * @param  string  $id  Selected size identifier.
     * @return array<string, mixed>
     */
    public static function find(string $environment, string $id): array
    {
        foreach (self::current()[$environment] ?? [] as $size) {
            if ($size['id'] === $id) {
                return $size;
            }
        }

        throw ValidationException::withMessages(['size' => Copy::text('pages.infrastructure.size-unavailable')]);
    }

    /**
     * Prepare selectable sizes and their worker allocations for each environment.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function options(): array
    {
        $catalog = self::current();
        foreach ($catalog as $environment => &$sizes) {
            foreach ($sizes as &$size) {
                $size['allocation'] = self::allocation($size, $environment);
            }
            unset($size);
        }
        unset($sizes);

        return $catalog;
    }

    /**
     * Describe portal sizes and their current fit on a worker.
     *
     * @param  string  $environment  Environment type.
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @return array<int, array<string, mixed>> Sizes with capacity verdicts.
     */
    public static function withCapacity(string $environment, array $status): array
    {
        $sizes = [];
        foreach (self::current()[$environment] as $size) {
            $allocation = self::allocation($size, $environment);
            $errors = [];
            try {
                ResourcePlans::assertEnvironmentSlots($status, [$environment]);
                ResourcePlans::assertCapacity(ResourcePlans::placementCapacity($status, 1), [$environment => $allocation]);
                ResourcePlans::assertHostingSizeCapacity($status, $environment, $size['id'], $allocation);
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
            }
            $sizes[] = $size + ['resources' => $allocation, 'available' => $errors === [], 'errors' => $errors];
        }

        return $sizes;
    }

    /**
     * Record the size identity and allocation actually reported by a worker.
     *
     * @param  string  $environment  Environment type.
     * @param  array<string, mixed>  $state  Validated worker environment.
     * @return array<string, mixed>|null Observed size, or null if unclassified.
     */
    public static function snapshotFromWorker(string $environment, array $state): ?array
    {
        $id = $state['size_id'] ?? null;
        if ($id === null) {
            return null;
        }
        foreach (self::current()[$environment] ?? [] as $size) {
            if ($size['id'] === $id) {
                return ['id' => $id, 'name' => $size['name'], 'allocation' => $state['resources']];
            }
        }

        return ['id' => $id, 'name' => $id, 'allocation' => $state['resources']];
    }

    /**
     * Require an exact current portal size for a new environment.
     *
     * @param  array<string, mixed>  $allocation  Requested worker allocation.
     * @param  string  $environment  Environment type.
     * @param  mixed  $id  Optional selected catalog identifier.
     * @return array<string, mixed> Matching size.
     */
    public static function assertAvailable(array $allocation, string $environment, mixed $id = null): array
    {
        foreach (self::current()[$environment] ?? [] as $size) {
            if (($id === null || $id === $size['id']) && self::allocation($size, $environment) == $allocation) {
                return $size;
            }
        }

        throw ValidationException::withMessages(['resources' => Copy::text('pages.infrastructure.choose-current-size')]);
    }
}
