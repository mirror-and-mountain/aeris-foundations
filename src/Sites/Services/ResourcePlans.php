<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Validation\ValidationException;
use JsonException;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class ResourcePlans
{
    public const ENVIRONMENTS = ['development', 'staging', 'production'];

    /**
     * Plan desired limits using the first environment's common limits.
     *
     * @param  array<string, mixed>  $allocation  Initial environment limits.
     * @param  string  $environment  Initial environment type.
     * @return array<string, array<string, mixed>> All three desired environment allocations.
     */
    public static function fromAllocation(array $allocation, string $environment): array
    {
        $plan = [];
        foreach (self::ENVIRONMENTS as $name) {
            $plan[$name] = ResourceAllocations::forClone($allocation, $environment, $name);
        }

        return $plan;
    }

    /**
     * Build matching profiles for all three possible environments.
     *
     * @return array<string, array<string, array<string, mixed>>> Named complete-site profiles.
     */
    public static function profiles(): array
    {
        $profiles = [];
        foreach (self::ENVIRONMENTS as $name) {
            foreach (ResourceAllocations::profiles($name) as $profile => $allocation) {
                $profiles[$profile][$name] = $allocation;
            }
        }

        return $profiles;
    }

    /**
     * Validate a nonempty set of environment allocations without unknown fields.
     *
     * @param  mixed  $plan  Untrusted submitted or worker-reported plan.
     * @return bool Whether the plan is valid.
     */
    public static function valid(mixed $plan): bool
    {
        if (! is_array($plan) || $plan === [] || array_diff(array_keys($plan), self::ENVIRONMENTS)) {
            return false;
        }
        foreach (array_keys($plan) as $name) {
            if (! ResourceAllocations::valid($plan[$name], $name)
                || array_diff(array_keys($plan[$name]), array_keys(ResourceAllocations::defaults($name)))) {
                return false;
            }
            foreach ($plan[$name] as $service => $limits) {
                if ($service !== 'disk_mb' && count($limits) !== 2) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Decode the plan without retaining credentials or silently replacing bad input.
     *
     * @param  array<string, mixed>  $input  Resource form input.
     * @param  string  $environment  Initial environment type.
     * @param  bool  $allowPartial  Accept an explicitly entitled subset of environments.
     * @return array<string, array<string, mixed>> Validated complete reservation.
     */
    public static function fromInput(array $input, string $environment, bool $allowPartial = false): array
    {
        if (! array_key_exists('resource_plan', $input)) {
            return self::fromAllocation(ResourceAllocations::fromInput($input, $environment), $environment);
        }
        $plan = $input['resource_plan'];
        if (is_string($plan)) {
            try {
                $plan = json_decode($plan, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw ValidationException::withMessages(['resources' => 'The complete site resource plan is not valid JSON.']);
            }
        }
        if (! self::valid($plan) || (! $allowPartial && array_diff(self::ENVIRONMENTS, array_keys($plan)))) {
            throw ValidationException::withMessages(['resources' => Copy::text('messages.sites.environments.plan.invalid')]);
        }

        return $plan;
    }

    /**
     * Read a funded plan or build an explicit adoption proposal for a legacy site.
     *
     * @param  Site  $site  Authorized source collection.
     * @return array<string, array<string, mixed>> Current or proposed reservation.
     */
    public static function forSite(Site $site): array
    {
        $site->loadMissing('environments', 'rootEnvironment');
        $root = $site->rootEnvironment;
        if ($root === null || ! ResourceAllocations::valid($root->resource_allocation, $root->name)) {
            throw new RuntimeException('The site has no verified resource allocation from which to plan its future environments.');
        }
        if ($site->resource_plan !== null && ! self::valid($site->resource_plan)) {
            throw new RuntimeException('The saved site resource plan is invalid. Inspect the worker before changing it.');
        }
        $plan = $site->resource_plan ?? self::fromAllocation($root->resource_allocation, $root->name);
        foreach ($site->environments as $environment) {
            if (! ResourceAllocations::valid($environment->resource_allocation, $environment->name)) {
                throw new RuntimeException('An environment has no verified resource allocation.');
            }
            if (! array_key_exists($environment->name, $plan)) {
                throw new RuntimeException(Copy::text('messages.sites.environments.plan.installed-not-included'));
            }
            $plan[$environment->name] = $environment->resource_allocation;
        }

        return $plan;
    }

    /**
     * Sum actual service ceilings, including optional and future services.
     *
     * @param  array<string, array<string, mixed>>  $plan  Validated reservation.
     * @return array{cpu_millis: int, memory_mb: int, disk_mb: int} Complete cost.
     */
    public static function total(array $plan): array
    {
        $total = ['cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0];
        foreach ($plan as $allocation) {
            $total['disk_mb'] += $allocation['disk_mb'];
            foreach ($allocation as $service => $limit) {
                if ($service !== 'disk_mb') {
                    $total['cpu_millis'] += $limit['cpu_millis'];
                    $total['memory_mb'] += $limit['memory_mb'];
                }
            }
        }

        return $total;
    }

    /**
     * Account installed environments and optional sequential restore headroom.
     *
     * @param  array<string, array<string, mixed>>  $plan  Desired limits.
     * @param  array<string, string>  $states  Installed environment states.
     * @param  bool  $restoreStopped  Include one stopped environment's temporary restore budget.
     * @return array{cpu_millis: int, memory_mb: int, disk_mb: int} Required reservation or restore peak.
     */
    public static function reservationTotal(array $plan, array $states, bool $restoreStopped = false): array
    {
        $total = ['cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0];
        $temporary = ['cpu_millis' => 0, 'memory_mb' => 0];
        foreach ($states as $name => $state) {
            if (! array_key_exists($name, $plan)) {
                throw ValidationException::withMessages(['resources' => Copy::text('messages.sites.environments.plan.installed-not-included')]);
            }
            $cost = self::total([$plan[$name]]);
            $total['disk_mb'] += $cost['disk_mb'];
            $stopped = in_array($state, ['stopped', 'removed'], true);
            foreach (['cpu_millis', 'memory_mb'] as $unit) {
                $total[$unit] += $cost[$unit];
                if ($stopped && $restoreStopped) {
                    $temporary[$unit] = max($temporary[$unit], $cost[$unit]);
                }
            }
        }
        foreach ($temporary as $unit => $value) {
            $total[$unit] += $value;
        }

        return $total;
    }

    /**
     * Expose only capacity fields needed by authorized resource editors.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @return array<string, mixed> Capacity without worker identity or credentials.
     */
    public static function publicStatus(array $status): array
    {
        return array_intersect_key($status, array_flip([
            'configured', 'hostname', 'budget', 'reserved', 'remaining', 'capacity', 'overhead',
            'disk_quota_supported', 'disk_budget_mb', 'disk_reserved_mb', 'disk_remaining_mb',
            'environment_reservations', 'environments_registered', 'environment_limit_supported',
            'max_environments', 'environment_slots_used', 'new_environment_overhead',
        ]));
    }

    /**
     * Check capacity for a new environment.
     *
     * @param  AerisWorker  $worker  Authorized worker client.
     * @param  array<string, mixed>  $allocation  New environment limits.
     * @param  string  $environment  Destination environment name.
     * @param  bool  $requireSize  Require a portal size for a new environment.
     * @param  string|null  $sizeId  Explicitly selected hosting-size identity.
     * @param  string|null  $siteId  Site gaining the environment, whose own planned space it may use.
     * @return array<string, mixed> Verified worker capacity.
     */
    public static function checkEnvironment(AerisWorker $worker, array $allocation, string $environment, bool $requireSize = false, ?string $sizeId = null, ?string $siteId = null): array
    {
        $status = self::status($worker, $siteId);
        if ($requireSize) {
            EnvironmentSizes::assertAvailable($allocation, $environment);
        }
        self::assertEnvironmentSlots($status, [$environment]);
        self::assertCapacity(self::placementCapacity($status, 1), [$environment => $allocation]);
        self::assertHostingSizeCapacity($status, $environment, $sizeId, $allocation);

        return $status;
    }

    /**
     * Deduct worker-reported per-environment overhead for a new placement.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @param  int  $count  Maximum concurrently charged new environments.
     * @return array<string, mixed> Capacity available to requested service allocations.
     */
    public static function placementCapacity(array $status, int $count): array
    {
        if (isset($status['new_environment_overhead'])) {
            foreach (['cpu_millis', 'memory_mb'] as $unit) {
                $status['remaining'][$unit] -= $status['new_environment_overhead'][$unit] * $count;
            }
        }

        return $status;
    }

    /**
     * Check available worker slots for each newly placed environment.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @param  array<int, string>  $environments  Environment types being added.
     * @return void
     */
    public static function assertEnvironmentSlots(array $status, array $environments): void
    {
        if (($status['environment_limit_supported'] ?? false) === true
            && $status['max_environments'] > 0
            && $status['max_environments'] < $status['environment_slots_used'] + count($environments)) {
            throw ValidationException::withMessages(['resources' => Copy::text('pages.provider-sizes.environment-slots-unavailable')]);
        }
        if (($status['environment_type_limits_supported'] ?? false) === true) {
            foreach (array_count_values($environments) as $environment => $count) {
                $limit = $status['environment_type_limits'][$environment];
                if ($limit > 0 && $status['environment_type_slots_used'][$environment] + $count > $limit) {
                    throw ValidationException::withMessages(['resources' => Copy::text('pages.provider-sizes.environment-slots-unavailable')]);
                }
            }
        }
    }

    /**
     * Check a classified request against a worker's authoritative hosting-size policy.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @param  string  $environment  Environment type.
     * @param  string|null  $sizeId  Explicit size identity.
     * @param  array<string, mixed>  $allocation  Requested resource allocation.
     * @param  string|null  $existingSizeId  Worker-confirmed size already occupying a slot.
     * @return void
     */
    public static function assertHostingSizeCapacity(array $status, string $environment, ?string $sizeId, array $allocation, ?string $existingSizeId = null): void
    {
        if (! isset($status['hosting_size_policy'])) {
            return;
        }
        $rule = $sizeId === null ? null : ($status['hosting_size_policy'][$environment][$sizeId] ?? null);
        $used = $sizeId === null ? null : ($status['hosting_size_slots_used'][$environment][$sizeId] ?? null);
        if ($sizeId !== null && $sizeId === $existingSizeId && (! is_int($used) || $used < 1)) {
            throw ValidationException::withMessages(['resources' => Copy::text('pages.provider-sizes.hosting-size-unavailable')]);
        }
        if ($sizeId !== null && $sizeId === $existingSizeId) {
            $used--;
        }
        if (! is_array($rule) || ($rule['resources'] ?? null) != $allocation || ! is_int($used)
            || ! is_int($rule['max_environments'] ?? null)
            || ($rule['max_environments'] > 0 && $used >= $rule['max_environments'])) {
            throw ValidationException::withMessages(['resources' => Copy::text('pages.provider-sizes.hosting-size-unavailable')]);
        }
    }

    /**
     * Read authoritative capacity, less space kept for plan environments not created yet.
     *
     * @param  AerisWorker  $worker  Authorized worker client.
     * @param  string|null  $exceptSiteId  Site whose own planned environments are being consumed or replaced.
     * @return array<string, mixed> Verified capacity.
     */
    public static function status(AerisWorker $worker, ?string $exceptSiteId = null): array
    {
        if ($worker->mutationsPaused()) {
            throw ValidationException::withMessages(['worker' => Copy::text('pages.workers.show.identity.paused')]);
        }
        try {
            $status = $worker->resourceStatus();
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['worker' => 'The worker resource capacity could not be verified.']);
        }
        self::assertSupported($status);
        if ($worker->connectionId() === null) {
            return $status;
        }

        return self::withReservations($status, app(PlannedReservations::class)->forWorker($worker->connectionId(), $exceptSiteId));
    }

    /**
     * Deduct planned environments from capacity as though they were already placed.
     *
     * @param  array<string, mixed>  $status  Worker capacity.
     * @param  array<int, array{name: string, allocation: array<string, mixed>, size_id: string|null}>  $reservations  Planned environments.
     * @return array<string, mixed> Capacity left for new placements.
     */
    public static function withReservations(array $status, array $reservations): array
    {
        foreach ($reservations as $reservation) {
            $name = $reservation['name'];
            $cost = self::total([$reservation['allocation']]);
            foreach (['cpu_millis', 'memory_mb'] as $unit) {
                if (is_int($status['remaining'][$unit] ?? null)) {
                    $status['remaining'][$unit] -= $cost[$unit] + ($status['new_environment_overhead'][$unit] ?? 0);
                }
            }
            if (is_int($status['disk_remaining_mb'] ?? null)) {
                $status['disk_remaining_mb'] -= $cost['disk_mb'];
            }
            if (is_int($status['environment_slots_used'] ?? null)) {
                $status['environment_slots_used']++;
            }
            if (($status['environment_type_limits_supported'] ?? false) === true) {
                $status['environment_type_slots_used'][$name] = ($status['environment_type_slots_used'][$name] ?? 0) + 1;
            }
            $id = $reservation['size_id'];
            if ($id !== null && isset($status['hosting_size_policy'][$name][$id])) {
                $status['hosting_size_slots_used'][$name][$id] = ($status['hosting_size_slots_used'][$name][$id] ?? 0) + 1;
            }
        }
        $status['planned_environments'] = ($status['planned_environments'] ?? 0) + count($reservations);

        return $status;
    }

    /**
     * Check environment allocations, optionally crediting existing retained resources.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @param  array<string, array<string, mixed>>  $plan  Proposed site reservation.
     * @param  array<string, int>  $credit  Existing reservation on the same worker.
     * @param  array<string, string>|null  $states  Installed or initially requested environments; null checks the whole plan.
     * @param  bool  $restoreStopped  Include sequential restore headroom.
     * @param  array<string, int>  $overhead  Additional worker service limits for this placement.
     * @return void
     */
    public static function assertCapacity(array $status, array $plan, array $credit = [],
        ?array $states = null, bool $restoreStopped = false, array $overhead = []): void
    {
        self::assertSupported($status);
        $total = $states === null ? self::total($plan) : self::reservationTotal($plan, $states, $restoreStopped);
        foreach ($overhead as $unit => $limit) {
            $total[$unit] += $limit;
        }
        foreach (['cpu_millis', 'memory_mb'] as $unit) {
            if (! $status['configured'] || $total[$unit] > $status['remaining'][$unit] + ($credit[$unit] ?? 0)) {
                throw ValidationException::withMessages(['resources' => "The requested environments need {$total['cpu_millis']} millicores and {$total['memory_mb']} MiB. The worker has insufficient available capacity. Reduce the limits or choose another worker."]);
            }
        }
        if ($total['disk_mb'] > 0 && ! $status['disk_quota_supported']) {
            throw ValidationException::withMessages(['resource_disk_mb' => 'This worker does not support the requested disk quotas.']);
        }
        if ($total['disk_mb'] > $status['disk_remaining_mb'] + ($credit['disk_mb'] ?? 0)) {
            throw ValidationException::withMessages(['resource_disk_mb' => 'The worker has insufficient disk quota capacity for these environments.']);
        }
    }

    /**
     * Propose smaller limits without exceeding capacity or raising source limits.
     *
     * @param  array<string, array<string, mixed>>  $plan  Preferred reservation.
     * @param  array<string, mixed>  $status  Current destination worker capacity.
     * @param  bool  $allowBelowRecommended  Explicitly allow worker-minimum sizing for a reviewed move.
     * @param  array<string, string>|null  $states  Environments being admitted; null checks all three.
     * @param  bool  $restoreStopped  Include temporary sequential restore requirements.
     * @return array<string, array<string, mixed>> Explicitly reviewable suggestion.
     */
    public static function suggest(array $plan, array $status, bool $allowBelowRecommended = false,
        ?array $states = null, bool $restoreStopped = false): array
    {
        self::assertSupported($status);
        $total = fn (array $value): array => $states === null ? self::total($value)
            : self::reservationTotal($value, $states, $restoreStopped);
        $minimum = array_map(ResourceAllocations::recommendedMinimum(...), $plan);
        if ($allowBelowRecommended) {
            $recommended = $total($minimum);
            foreach (ResourceAllocations::MINIMUM_LIMITS as $unit => $floor) {
                if ($recommended[$unit] <= $status['remaining'][$unit]) {
                    continue;
                }
                foreach ($minimum as &$allocation) {
                    foreach ($allocation as $service => &$limits) {
                        if ($service !== 'disk_mb' && $limits[$unit] > 0) {
                            $limits[$unit] = $floor;
                        }
                    }
                    unset($limits);
                }
                unset($allocation);
            }
        }
        self::assertCapacity($status, $minimum, states: $states, restoreStopped: $restoreStopped);
        $wanted = $total($plan);
        $base = $total($minimum);
        foreach (['cpu_millis', 'memory_mb'] as $unit) {
            if ($wanted[$unit] <= $status['remaining'][$unit]) {
                continue;
            }
            $space = $status['remaining'][$unit] - $base[$unit];
            $excess = $wanted[$unit] - $base[$unit];
            foreach ($plan as $name => &$allocation) {
                if ($states !== null && ! array_key_exists($name, $states)) {
                    continue;
                }
                foreach ($allocation as $service => $limits) {
                    if ($service === 'disk_mb') {
                        continue;
                    }
                    $floor = $minimum[$name][$service][$unit];
                    $allocation[$service][$unit] = $floor + intdiv(($allocation[$service][$unit] - $floor) * $space, $excess);
                }
            }
            unset($allocation);
        }
        self::assertCapacity($status, $plan, states: $states, restoreStopped: $restoreStopped);

        return $plan;
    }

    /**
     * Build ordered, worker-sized profiles without exceeding the available capacity.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @param  array<string, string>  $states  Environments charged for this operation.
     * @param  bool  $restoreStopped  Include temporary restore headroom.
     * @return array<string, array<string, array<string, mixed>>> Fitted profiles.
     */
    public static function fittingProfiles(array $status, array $states, bool $restoreStopped = false): array
    {
        $profiles = self::profiles();
        foreach ($profiles as &$plan) {
            $preferred = $plan;
            $plan = self::suggest($plan, $status, true, $states, $restoreStopped);
            if ($plan !== $preferred) {
                foreach ($plan as $environment => &$allocation) {
                    foreach ($allocation as $service => &$limits) {
                        if ($service === 'disk_mb') {
                            continue;
                        }
                        foreach (['cpu_millis' => 25, 'memory_mb' => 64] as $unit => $step) {
                            if ($limits[$unit] > 0 && $limits[$unit] !== $preferred[$environment][$service][$unit]) {
                                $floor = ResourceAllocations::MINIMUM_LIMITS[$unit];
                                $step = $limits[$unit] < $step ? $floor : $step;
                                $limits[$unit] = max($floor, intdiv($limits[$unit], $step) * $step);
                            }
                        }
                    }
                    unset($limits);
                }
                unset($allocation);
            }
            self::assertCapacity($status, $plan, states: $states, restoreStopped: $restoreStopped);
        }
        unset($plan);
        foreach (['standard' => 'lightweight', 'expanded' => 'standard'] as $name => $previous) {
            $candidate = $profiles[$name];
            foreach ($candidate as $environment => &$allocation) {
                foreach ($allocation as $service => &$limits) {
                    if ($service !== 'disk_mb') {
                        foreach (['cpu_millis', 'memory_mb'] as $unit) {
                            $limits[$unit] = max($limits[$unit], $profiles[$previous][$environment][$service][$unit]);
                        }
                    }
                }
                unset($limits);
            }
            unset($allocation);
            $base = self::reservationTotal($profiles[$previous], $states, $restoreStopped);
            $wanted = self::reservationTotal($candidate, $states, $restoreStopped);
            foreach (['cpu_millis' => 25, 'memory_mb' => 64] as $unit => $step) {
                if ($wanted[$unit] <= $status['remaining'][$unit]) {
                    continue;
                }
                $space = $status['remaining'][$unit] - $base[$unit];
                $excess = $wanted[$unit] - $base[$unit];
                foreach ($candidate as $environment => &$allocation) {
                    if (! isset($states[$environment])) {
                        continue;
                    }
                    foreach ($allocation as $service => &$limits) {
                        if ($service !== 'disk_mb' && $limits[$unit] > 0) {
                            $floor = $profiles[$previous][$environment][$service][$unit];
                            $value = $floor + intdiv(($limits[$unit] - $floor) * $space, $excess);
                            $limits[$unit] = max($floor, intdiv($value, $step) * $step);
                        }
                    }
                    unset($limits);
                }
                unset($allocation);
            }
            self::assertCapacity($status, $candidate, states: $states, restoreStopped: $restoreStopped);
            $profiles[$name] = $candidate;
        }

        return $profiles;
    }

    /**
     * Refuse to promise reservations that an older worker cannot enforce.
     *
     * @param  array<string, mixed>  $status  Validated capacity payload.
     * @return void
     */
    private static function assertSupported(array $status): void
    {
        if (($status['environment_reservations'] ?? false) !== true) {
            throw ValidationException::withMessages(['worker' => Copy::text('forms.sites.resource-plan.unsupported')]);
        }
    }
}
