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
     * Validate worker-advertised size overrides and their ordering.
     *
     * @param  mixed  $overrides  Untrusted advertised profiles.
     * @return bool Whether all supplied sizes are valid and ordered.
     */
    public static function validProfileOverrides(mixed $overrides): bool
    {
        $names = ['lightweight', 'standard', 'expanded'];
        if (! is_array($overrides) || $overrides === [] || array_diff(array_keys($overrides), $names)) {
            return false;
        }
        $previous = null;
        foreach ($names as $name) {
            if (! array_key_exists($name, $overrides)) {
                continue;
            }
            $plan = $overrides[$name];
            if (! self::valid($plan) || array_filter($plan, fn ($allocation) => $allocation['disk_mb'] !== 0)) {
                return false;
            }
            if ($previous !== null) {
                foreach ($plan as $environment => $allocation) {
                    foreach ($allocation as $service => $limits) {
                        if ($service !== 'disk_mb') {
                            foreach (['cpu_millis', 'memory_mb'] as $unit) {
                                if ($limits[$unit] < $previous[$environment][$service][$unit]) {
                                    return false;
                                }
                            }
                        }
                    }
                }
            }
            $previous = $plan;
        }

        return true;
    }

    /**
     * Resolve the exact sizes a worker opted to advertise without adjusting them.
     *
     * @param  array<string, mixed>  $status  Verified worker status.
     * @return array<string, array<string, array<string, mixed>>> Advertised plans.
     */
    public static function advertisedProfiles(array $status): array
    {
        $profiles = ($status['size_presets'] ?? null) === 'recommended' ? self::profiles() : [];
        $profiles = array_replace($profiles, $status['size_profiles'] ?? []);
        if ($profiles !== [] && ! self::validProfileOverrides($profiles)) {
            throw ValidationException::withMessages(['resources' => 'The worker advertised incompatible environment sizes.']);
        }

        return array_replace(array_intersect_key(array_flip(['lightweight', 'standard', 'expanded']), $profiles), $profiles);
    }

    /**
     * Require the new environment to use a size advertised by its worker.
     *
     * @param  array<string, mixed>  $status  Verified worker status.
     * @param  array<string, mixed>  $allocation  Requested CPU, memory and disk limits.
     * @param  string  $environment  Requested environment type.
     * @return void
     */
    public static function assertAdvertisedSize(array $status, array $allocation, string $environment): void
    {
        foreach (self::advertisedProfiles($status) as $plan) {
            $candidate = $plan[$environment];
            $candidate['disk_mb'] = $allocation['disk_mb'];
            if ($candidate == $allocation) {
                return;
            }
        }
        throw ValidationException::withMessages(['resources' => 'Choose an environment size advertised by this worker.']);
    }

    /**
     * Validate all three allocations without accepting unknown service fields.
     *
     * @param  mixed  $plan  Untrusted submitted or worker-reported plan.
     * @return bool Whether the complete plan is valid.
     */
    public static function valid(mixed $plan): bool
    {
        if (! is_array($plan) || count($plan) !== 3 || array_diff(self::ENVIRONMENTS, array_keys($plan))) {
            return false;
        }
        foreach (self::ENVIRONMENTS as $name) {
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
     * @return array<string, array<string, mixed>> Validated complete reservation.
     */
    public static function fromInput(array $input, string $environment): array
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
        if (! self::valid($plan)) {
            throw ValidationException::withMessages(['resources' => 'Provide valid resource limits for development, staging and production.']);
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
        if ($site->resource_plan !== null) {
            if (! self::valid($site->resource_plan)) {
                throw new RuntimeException('The saved site resource reservation is invalid. Inspect the worker before changing it.');
            }

            return $site->resource_plan;
        }
        $site->loadMissing('environments', 'rootEnvironment');
        $root = $site->rootEnvironment;
        if ($root === null || ! ResourceAllocations::valid($root->resource_allocation, $root->name)) {
            throw new RuntimeException('The site has no verified resource allocation from which to plan its future environments.');
        }
        $plan = self::fromAllocation($root->resource_allocation, $root->name);
        foreach ($site->environments as $environment) {
            if (! ResourceAllocations::valid($environment->resource_allocation, $environment->name)) {
                throw new RuntimeException('An environment has no verified resource allocation.');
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
     * @param  bool  $reserveAll  Guarantee all three environments, including future slots.
     * @return array{cpu_millis: int, memory_mb: int, disk_mb: int} Required reservation or restore peak.
     */
    public static function reservationTotal(array $plan, array $states, bool $restoreStopped = false, bool $reserveAll = false): array
    {
        if ($reserveAll) {
            return self::total($plan);
        }
        $total = ['cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0];
        $temporary = ['cpu_millis' => 0, 'memory_mb' => 0];
        foreach ($states as $name => $state) {
            $cost = self::total([$plan[$name]]);
            $total['disk_mb'] += $cost['disk_mb'];
            $released = $name !== 'production' && in_array($state, ['stopped', 'removed'], true);
            foreach (['cpu_millis', 'memory_mb'] as $unit) {
                if (! $released) {
                    $total[$unit] += $cost[$unit];
                } elseif ($restoreStopped) {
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
            'full_site_reservations', 'hybrid_reservations', 'site_limit', 'sites_reserved', 'sites_remaining', 'legacy_sites',
            'environments_registered', 'environment_limit', 'environments_remaining', 'size_profiles', 'size_presets',
        ]));
    }

    /**
     * Keep an environment within its already funded service and storage ceilings.
     *
     * @param  array<string, mixed>  $allocation  Validated environment limits.
     * @param  array<string, mixed>  $ceiling  Its funded environment allowance.
     * @return void
     */
    public static function assertWithin(array $allocation, array $ceiling): void
    {
        foreach ($allocation as $service => $limits) {
            if ($service === 'disk_mb') {
                if ($ceiling[$service] > 0 && ($limits === 0 || $limits > $ceiling[$service])) {
                    throw ValidationException::withMessages(['resources' => 'The disk limit exceeds this environment\'s funded reservation. Update the complete site reservation first.']);
                }
            } elseif ($limits['cpu_millis'] > $ceiling[$service]['cpu_millis'] || $limits['memory_mb'] > $ceiling[$service]['memory_mb']) {
                throw ValidationException::withMessages(['resources' => "The {$service} limits exceed this environment's funded reservation. Update the complete site reservation first."]);
            }
        }
    }

    /**
     * Admit a new environment and, when needed, a worker-local site slot.
     *
     * @param  AerisWorker  $worker  Authorized worker client.
     * @param  Site  $site  Collection owning the funded slot.
     * @param  array<string, mixed>  $allocation  New environment limits.
     * @param  string  $environment  Destination environment name.
     * @param  bool  $requireSize  Require an advertised size for a new environment.
     * @param  bool  $newSite  Whether this worker must also admit a new site root.
     * @return void
     */
    public static function checkSlot(AerisWorker $worker, Site $site, array $allocation, string $environment, bool $requireSize = false, bool $newSite = false): void
    {
        $status = self::status($worker);
        if ($requireSize) {
            self::assertAdvertisedSize($status, $allocation, $environment);
        }
        self::assertSlotCapacity($status, $site, $allocation, $environment, $newSite);
    }

    /**
     * Check an existing site's funded slot against a verified worker snapshot.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @param  Site  $site  Collection owning the slot.
     * @param  array<string, mixed>  $allocation  Requested limits.
     * @param  string  $environment  Destination environment name.
     * @param  bool  $newSite  Whether this worker must also admit a new site root.
     * @return void
     */
    public static function assertSlotCapacity(array $status, Site $site, array $allocation, string $environment, bool $newSite = false): void
    {
        self::assertEnvironmentCapacity($status);
        if ($site->reserve_all_environments) {
            abort_if($newSite, 409);
            if (! self::valid($site->resource_plan)) {
                throw ValidationException::withMessages(['resources' => 'The guaranteed site plan could not be verified. Reconcile the worker before adding an environment.']);
            }

            self::assertWithin($allocation, $site->resource_plan[$environment]);
            self::assertCapacity($status, [], newSite: false);

            return;
        }
        self::assertCapacity($status, [$environment => $allocation], newSite: $newSite);
    }

    /**
     * Check space for additional environment records.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @param  int  $count  Number of new records.
     * @return void
     */
    public static function assertEnvironmentCapacity(array $status, int $count = 1): void
    {
        if (($status['environment_limit'] ?? null) !== null && $status['environments_remaining'] < $count) {
            throw ValidationException::withMessages(['worker' => 'This worker has reached its environment limit. Stopped and failed environments still count.']);
        }
    }

    /**
     * Read authoritative capacity while respecting certificate maintenance.
     *
     * @param  AerisWorker  $worker  Authorized worker client.
     * @return array<string, mixed> Verified capacity and site-slot information.
     */
    public static function status(AerisWorker $worker): array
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

        return $status;
    }

    /**
     * Check a whole site, optionally crediting its existing funded reservation.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @param  array<string, array<string, mixed>>  $plan  Proposed site reservation.
     * @param  array<string, int>  $credit  Existing reservation on the same worker.
     * @param  bool  $newSite  Whether a new logical site slot is needed.
     * @param  array<string, string>|null  $states  Installed or initially requested environments; null checks the whole plan.
     * @param  bool  $restoreStopped  Include sequential restore headroom.
     * @param  bool  $reserveAll  Reserve all desired environments regardless of state.
     * @return void
     */
    public static function assertCapacity(array $status, array $plan, array $credit = [], bool $newSite = true,
        ?array $states = null, bool $restoreStopped = false, bool $reserveAll = false): void
    {
        self::assertSupported($status);
        if ($newSite) {
            self::assertEnvironmentCapacity($status, $states === null ? 1 : count($states));
        }
        $total = $states === null ? self::total($plan) : self::reservationTotal($plan, $states, $restoreStopped, $reserveAll);
        foreach (['cpu_millis', 'memory_mb'] as $unit) {
            if (! $status['configured'] || $total[$unit] > $status['remaining'][$unit] + ($credit[$unit] ?? 0)) {
                throw ValidationException::withMessages(['resources' => "The requested environments need {$total['cpu_millis']} millicores and {$total['memory_mb']} MiB. The worker has insufficient available capacity. Reduce the limits or choose another worker."]);
            }
        }
        if ($newSite && $status['sites_remaining'] <= 0) {
            throw ValidationException::withMessages(['worker' => "This worker has reached its limit of {$status['site_limit']} reserved sites. Stopped and retained sites still occupy a slot."]);
        }
        if ($total['disk_mb'] > 0 && ! $status['disk_quota_supported']) {
            throw ValidationException::withMessages(['resource_disk_mb' => 'This worker does not support the disk quotas required by the complete site plan.']);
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
     * @param  bool  $reserveAll  Guarantee all three environments.
     * @param  bool  $newSite  Whether a new logical site slot is needed.
     * @return array<string, array<string, mixed>> Explicitly reviewable suggestion.
     */
    public static function suggest(array $plan, array $status, bool $allowBelowRecommended = false,
        ?array $states = null, bool $restoreStopped = false, bool $reserveAll = false, bool $newSite = true): array
    {
        self::assertSupported($status);
        $total = fn (array $value): array => $states === null ? self::total($value)
            : self::reservationTotal($value, $states, $restoreStopped, $reserveAll);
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
        self::assertCapacity($status, $minimum, newSite: $newSite, states: $states, restoreStopped: $restoreStopped, reserveAll: $reserveAll);
        $wanted = $total($plan);
        $base = $total($minimum);
        foreach (['cpu_millis', 'memory_mb'] as $unit) {
            if ($wanted[$unit] <= $status['remaining'][$unit]) {
                continue;
            }
            $space = $status['remaining'][$unit] - $base[$unit];
            $excess = $wanted[$unit] - $base[$unit];
            foreach ($plan as $name => &$allocation) {
                if ($states !== null && ! $reserveAll && (! array_key_exists($name, $states)
                    || (! $restoreStopped && $name !== 'production' && in_array($states[$name], ['stopped', 'removed'], true)))) {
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
        self::assertCapacity($status, $plan, newSite: $newSite, states: $states, restoreStopped: $restoreStopped, reserveAll: $reserveAll);

        return $plan;
    }

    /**
     * Build ordered, worker-sized profiles without exceeding the available capacity.
     *
     * @param  array<string, mixed>  $status  Verified worker capacity.
     * @param  array<string, string>  $states  Environments charged for this operation.
     * @param  bool  $restoreStopped  Include temporary restore headroom.
     * @param  bool  $reserveAll  Charge future and stopped environments.
     * @param  bool  $newSite  Require an available site slot.
     * @return array<string, array<string, array<string, mixed>>> Fitted profiles.
     */
    public static function fittingProfiles(array $status, array $states, bool $restoreStopped = false,
        bool $reserveAll = false, bool $newSite = true): array
    {
        $overrides = $status['size_profiles'] ?? [];
        if ($overrides !== [] && ! self::validProfileOverrides($overrides)) {
            throw ValidationException::withMessages(['resources' => 'The worker advertised invalid environment sizes.']);
        }
        $profiles = array_replace(self::profiles(), $overrides);
        $names = array_keys($profiles);
        foreach ($names as $index => $name) {
            if (isset($overrides[$name])) {
                continue;
            }
            foreach ($profiles[$name] as $environment => &$allocation) {
                foreach ($allocation as $service => &$limits) {
                    if ($service === 'disk_mb') {
                        continue;
                    }
                    foreach (['cpu_millis', 'memory_mb'] as $unit) {
                        foreach ($names as $otherIndex => $other) {
                            if (! isset($overrides[$other])) {
                                continue;
                            }
                            $bound = $overrides[$other][$environment][$service][$unit];
                            $limits[$unit] = $otherIndex < $index ? max($limits[$unit], $bound) : min($limits[$unit], $bound);
                        }
                    }
                }
                unset($limits);
            }
            unset($allocation);
        }
        foreach ($profiles as &$plan) {
            $preferred = $plan;
            $plan = self::suggest($plan, $status, true, $states, $restoreStopped, $reserveAll, $newSite);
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
            self::assertCapacity($status, $plan, newSite: $newSite, states: $states, restoreStopped: $restoreStopped, reserveAll: $reserveAll);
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
            $base = self::reservationTotal($profiles[$previous], $states, $restoreStopped, $reserveAll);
            $wanted = self::reservationTotal($candidate, $states, $restoreStopped, $reserveAll);
            foreach (['cpu_millis' => 25, 'memory_mb' => 64] as $unit => $step) {
                if ($wanted[$unit] <= $status['remaining'][$unit]) {
                    continue;
                }
                $space = $status['remaining'][$unit] - $base[$unit];
                $excess = $wanted[$unit] - $base[$unit];
                foreach ($candidate as $environment => &$allocation) {
                    if (! $reserveAll && (! isset($states[$environment])
                        || (! $restoreStopped && $environment !== 'production' && in_array($states[$environment], ['stopped', 'removed'], true)))) {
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
            self::assertCapacity($status, $candidate, newSite: $newSite, states: $states, restoreStopped: $restoreStopped, reserveAll: $reserveAll);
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
        if (($status['hybrid_reservations'] ?? false) !== true) {
            throw ValidationException::withMessages(['worker' => Copy::text('forms.sites.resource-plan.unsupported')]);
        }
    }
}
