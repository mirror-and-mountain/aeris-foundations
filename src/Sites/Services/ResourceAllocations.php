<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class ResourceAllocations
{
    public const MINIMUM_LIMITS = ['cpu_millis' => 10, 'memory_mb' => 16];

    /** Services that only run in development environments. */
    public const DEVELOPMENT_SERVICES = ['editor', 'test_db'];

    private const RECOMMENDED_MINIMUMS = [
        'app' => ['cpu_millis' => 500, 'memory_mb' => 512],
        'database' => ['cpu_millis' => 250, 'memory_mb' => 512],
        'setup' => ['cpu_millis' => 250, 'memory_mb' => 512],
        'ssh' => ['cpu_millis' => 100, 'memory_mb' => 256],
        'editor' => ['cpu_millis' => 250, 'memory_mb' => 512],
        'test_db' => ['cpu_millis' => 100, 'memory_mb' => 256],
    ];

    /**
     * Validate a complete worker allocation for its environment type.
     *
     * @param  mixed  $allocation  Candidate service limits and disk quota.
     * @param  string  $environment  Environment type that decides its services.
     * @return bool Whether the allocation contains exactly the supported services.
     */
    public static function valid(mixed $allocation, string $environment): bool
    {
        if (! is_array($allocation) || ! is_int($allocation['disk_mb'] ?? null) || $allocation['disk_mb'] < 0 || $allocation['disk_mb'] > 1048576) {
            return false;
        }
        if (array_diff(array_keys($allocation), array_keys(self::defaults($environment))) !== []) {
            return false;
        }
        foreach (array_keys(self::defaults($environment)) as $service) {
            if ($service === 'disk_mb') {
                continue;
            }
            $limit = $allocation[$service] ?? null;
            if (! is_array($limit) || ! is_int($limit['cpu_millis'] ?? null) || ! is_int($limit['memory_mb'] ?? null)) {
                return false;
            }
            $unused = $environment !== 'development' && in_array($service, self::DEVELOPMENT_SERVICES, true);
            if ($unused ? ($limit['cpu_millis'] !== 0 || $limit['memory_mb'] !== 0)
                : ($limit['cpu_millis'] < self::MINIMUM_LIMITS['cpu_millis'] || $limit['cpu_millis'] > 1000000
                    || $limit['memory_mb'] < self::MINIMUM_LIMITS['memory_mb'] || $limit['memory_mb'] > 1048576)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Return initial service limits, including an unlimited disk choice.
     *
     * @return array<string, mixed>
     */
    public static function defaults(string $environment): array
    {
        $development = $environment === 'development';

        return [
            'app' => ['cpu_millis' => 750, 'memory_mb' => 768],
            'database' => ['cpu_millis' => 500, 'memory_mb' => 512],
            'setup' => ['cpu_millis' => 500, 'memory_mb' => 512],
            'ssh' => ['cpu_millis' => 250, 'memory_mb' => $development ? 512 : 256],
            'editor' => ['cpu_millis' => $development ? 500 : 0, 'memory_mb' => $development ? 512 : 0],
            'test_db' => ['cpu_millis' => $development ? 250 : 0, 'memory_mb' => $development ? 256 : 0],
            'disk_mb' => 0,
        ];
    }

    /**
     * Offer fixed CPU and memory profiles without changing storage choices.
     *
     * @param  string  $environment  Environment type, including its optional services.
     * @return array<string, array<string, mixed>> Named allocation profiles.
     */
    public static function profiles(string $environment): array
    {
        $standard = self::defaults($environment);
        $expanded = $standard;
        foreach ($expanded as $service => &$limits) {
            if ($service !== 'disk_mb') {
                foreach ($limits as &$value) {
                    $value *= 2;
                }
                unset($value);
            }
        }
        unset($limits);

        return ['lightweight' => self::recommendedMinimum($standard), 'standard' => $standard, 'expanded' => $expanded];
    }

    /**
     * Reduce to recommendation floors without raising smaller source limits.
     *
     * @param  array<string, mixed>  $allocation  Valid preferred service limits.
     * @return array<string, mixed> Reduced limits with unused services and disk preserved.
     */
    public static function recommendedMinimum(array $allocation): array
    {
        $minimums = self::RECOMMENDED_MINIMUMS;
        if ($allocation['editor']['memory_mb'] > 0) {
            $minimums['ssh']['cpu_millis'] = 250;
            $minimums['ssh']['memory_mb'] = 512;
        }
        foreach ($minimums as $service => $limits) {
            foreach ($limits as $unit => $floor) {
                $allocation[$service][$unit] = min($allocation[$service][$unit], $floor);
            }
        }

        return $allocation;
    }

    /**
     * Validate form fields and normalize the allocation sent to the worker.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function fromInput(array $input, string $environment): array
    {
        $allocation = self::defaults($environment);
        $rules = [];
        foreach ($allocation as $service => $limits) {
            if ($service === 'disk_mb' || ($environment !== 'development' && in_array($service, self::DEVELOPMENT_SERVICES, true))) {
                continue;
            }
            foreach ($limits as $unit => $default) {
                $key = "resource_{$service}_{$unit}";
                $rules[$key] = ['sometimes', 'required', 'integer', $unit === 'cpu_millis' ? 'between:10,1000000' : 'between:16,1048576'];
            }
        }
        $rules['resource_disk_mb'] = ['required', 'integer', 'between:0,1048576'];
        $values = Validator::make($input, $rules)->validate();
        foreach ($allocation as $service => $limits) {
            if ($service === 'disk_mb') {
                $allocation[$service] = (int) $values['resource_disk_mb'];

                continue;
            }
            foreach ($limits as $unit => $default) {
                $allocation[$service][$unit] = (int) ($values["resource_{$service}_{$unit}"] ?? $default);
            }
        }

        return $allocation;
    }

    /**
     * Preflight one placement against the authoritative worker.
     *
     * @param  array<string, mixed>  $allocation
     * @return array<string, mixed> Verified worker status.
     */
    public static function check(AerisWorker $worker, array $allocation): array
    {
        return self::checkMany($worker, [$allocation]);
    }

    /**
     * Carry disk and common service limits into a new environment slot.
     *
     * @return array<string, mixed>
     */
    public static function forClone(mixed $source, string $sourceEnvironment, string $destination): array
    {
        if (! self::valid($source, $sourceEnvironment)) {
            throw ValidationException::withMessages(['resources' => 'The source environment has no verified resource allocation.']);
        }
        $allocation = self::defaults($destination);
        foreach (['app', 'database', 'setup', 'ssh', 'disk_mb'] as $service) {
            $allocation[$service] = $source[$service];
        }
        if ($sourceEnvironment === 'development' && $destination === 'development') {
            foreach (self::DEVELOPMENT_SERVICES as $service) {
                $allocation[$service] = $source[$service];
            }
        }

        return $allocation;
    }

    /**
     * Preflight the aggregate resources of an entire destination placement.
     *
     * @param  array<int, array<string, mixed>>  $allocations
     * @return array<string, mixed> Verified worker status.
     */
    public static function checkMany(AerisWorker $worker, array $allocations): array
    {
        self::assertAvailable($worker);
        try {
            $status = $worker->resourceStatus();
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['worker' => 'The worker resource capacity could not be verified.']);
        }
        $cpu = 0;
        $memory = 0;
        $disk = 0;
        foreach ($allocations as $allocation) {
            foreach ($allocation as $key => $limit) {
                if ($key !== 'disk_mb') {
                    $cpu += $limit['cpu_millis'];
                    $memory += $limit['memory_mb'];
                }
            }
            if (($allocation['disk_mb'] ?? 0) > 0 && ! $status['disk_quota_supported']) {
                throw ValidationException::withMessages(['resource_disk_mb' => 'This worker does not support disk quotas.']);
            }
            $disk += $allocation['disk_mb'];
        }
        if (! $status['configured'] || $status['remaining']['cpu_millis'] < $cpu || $status['remaining']['memory_mb'] < $memory) {
            throw ValidationException::withMessages(['worker' => 'The worker has insufficient configured CPU or memory capacity.']);
        }
        if ($disk > $status['disk_remaining_mb']) {
            throw ValidationException::withMessages(['resource_disk_mb' => 'The worker has insufficient disk quota capacity.']);
        }

        return $status;
    }

    /**
     * Verify a stopped worker allocation and its actually retained reservation.
     *
     * @param  AerisWorker  $worker  Authorized worker client.
     * @param  array<string, mixed>  $old  Previously verified allocation.
     * @param  string  $slug  Worker environment identifier.
     * @param  string|null  $siteId  Site being resized, whose own planned space is not deducted.
     * @return array{capacity: array<string, mixed>, credit: array<string, int>, overhead: array<string, int>, size_id: string|null} Authoritative edit capacity, credit and service overhead.
     */
    public static function editCapacity(AerisWorker $worker, array $old, string $slug, ?string $siteId = null): array
    {
        $status = ResourcePlans::status($worker, $siteId);
        $observed = $worker->getSite($slug);
        if ($observed['status'] !== 'stopped' || ($observed['resources'] ?? null) != $old) {
            throw ValidationException::withMessages(['resources' => 'The worker must confirm that this environment is stopped and its limits are unchanged. Refresh the environment before resizing.']);
        }
        $overhead = $observed['resource_overhead'] ?? null;
        if (! is_array($overhead)) {
            throw ValidationException::withMessages(['resources' => Copy::text('forms.sites.resource-plan.resize-overhead-unavailable')]);
        }
        $credit = $observed['reserved_resources'] ?? null;
        $maximum = ResourcePlans::total([$old]);
        foreach ($overhead as $unit => $limit) {
            $maximum[$unit] += $limit;
        }
        if (! is_array($credit)) {
            throw new RuntimeException('The worker did not report this environment\'s retained resource reservation.');
        }
        foreach ($maximum as $unit => $limit) {
            if (! is_int($credit[$unit] ?? null) || $credit[$unit] < 0 || $credit[$unit] > $limit
                || ($unit === 'disk_mb' && $credit[$unit] !== $limit)) {
                throw new RuntimeException('The worker reported an invalid retained resource reservation.');
            }
        }

        return ['capacity' => $status, 'credit' => $credit, 'overhead' => $overhead, 'size_id' => $observed['size_id'] ?? null];
    }

    /**
     * Check an edit without crediting CPU or memory already released by a stop.
     *
     * @param  AerisWorker  $worker  Authorized worker client.
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $next
     * @param  array<string, int>  $credit  Authoritative retained reservation, never guessed from old limits.
     * @param  array<string, mixed>|null  $status  Already verified worker capacity.
     * @param  array<string, int>  $overhead  Worker-reported limits for services outside the allocation.
     * @return void
     */
    public static function checkEdit(AerisWorker $worker, array $old, array $next, array $credit = [], ?array $status = null, array $overhead = []): void
    {
        self::assertAvailable($worker);
        $status ??= ResourcePlans::status($worker);
        if ($next['disk_mb'] !== $old['disk_mb'] && ($next['disk_mb'] === 0 || $old['disk_mb'] === 0)) {
            throw ValidationException::withMessages(['resource_disk_mb' => 'Switching between quota-backed and unlimited storage requires migration.']);
        }
        ResourcePlans::assertCapacity($status, [$next], $credit, overhead: $overhead);
    }

    private static function assertAvailable(AerisWorker $worker): void
    {
        if ($worker->mutationsPaused()) {
            throw ValidationException::withMessages(['worker' => Copy::text('pages.workers.show.identity.paused')]);
        }
    }
}
