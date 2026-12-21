<?php

namespace MM\Aeris\Workers\Services;

use JsonException;
use MM\Aeris\Sites\Services\ResourcePlans;
use RuntimeException;
use stdClass;

class InfrastructureInstallationPolicy
{
    /**
     * Validate the recorded policy without replacing it with current catalog values.
     *
     * @param  stdClass  $run  Authenticated provisioning run.
     * @return array{policy: stdClass, profile: stdClass, releases: ?stdClass} Recorded snapshot.
     */
    public function forRun(stdClass $run): array
    {
        try {
            $raw = $run->installation_policy ?? null;
            if (! is_string($raw) || strlen($raw) > 262144) {
                throw new RuntimeException;
            }
            $policy = json_decode($raw, flags: JSON_THROW_ON_ERROR);
            $profile = json_decode($run->profile_payload ?? '', flags: JSON_THROW_ON_ERROR);
            $releases = null;
            if (($run->release_snapshot ?? null) !== null) {
                if (! is_string($run->release_snapshot) || strlen($run->release_snapshot) > 1024) {
                    throw new RuntimeException;
                }
                $releases = json_decode($run->release_snapshot, flags: JSON_THROW_ON_ERROR);
                if (! is_object($releases) || ! ProvisioningRelease::valid((array) $releases)) {
                    throw new RuntimeException;
                }
            }
            $profileFields = ['schema_version', 'pool_mode', 'system_disk_gb', 'worker'];
            if (is_object($profile) && property_exists($profile, 'releases')) {
                $profileFields[] = 'releases';
                if (! is_object($profile->releases) || ! ProvisioningRelease::valid((array) $profile->releases)
                    || $releases === null || $profile->releases != $releases) {
                    throw new RuntimeException;
                }
            }
            if (! $this->hasFields($policy, ['schema_version', 'site_disk_mb', 'resources'])
                || $policy->schema_version !== 1
                || ! $this->hasFields($profile, $profileFields)
                || $profile->schema_version !== 1 || ! in_array($profile->pool_mode, ['shared', 'dedicated-site', 'dedicated-organization'], true)
                || ! is_int($profile->system_disk_gb) || $profile->system_disk_gb < 10 || $profile->system_disk_gb > 1000000
                || ! $this->hasFields($profile->worker, ['api_port', 'site_cpu_millis', 'site_memory_mb', 'site_disk_mb'])
                || ! is_int($profile->worker->api_port) || $profile->worker->api_port < 1024 || $profile->worker->api_port > 65535
                || ! $this->hasFields($policy->resources, [
                    'cpu_millis', 'memory_mb', 'max_environments', 'environment_type_limits', 'hosting_size_policy',
                ])) {
                throw new RuntimeException;
            }
            $resources = $policy->resources;
            foreach (['site_disk_mb' => $policy->site_disk_mb, 'site_cpu_millis' => $resources->cpu_millis,
                'site_memory_mb' => $resources->memory_mb] as $field => $value) {
                if (! is_int($value) || $value < 1 || $value > 1000000000
                    || ($profile->worker->{$field} ?? null) !== $value) {
                    throw new RuntimeException;
                }
            }
            if ($policy->site_disk_mb >= $profile->system_disk_gb * 1000) {
                throw new RuntimeException;
            }
            if (! is_int($resources->max_environments) || $resources->max_environments < 1
                || $resources->max_environments > 1000000
                || ! $this->hasFields($resources->environment_type_limits, ResourcePlans::ENVIRONMENTS)
                || ! is_object($resources->hosting_size_policy)) {
                throw new RuntimeException;
            }
            foreach ($resources->environment_type_limits as $limit) {
                if (! is_int($limit) || $limit < 0 || $limit > 1000000) {
                    throw new RuntimeException;
                }
            }
            foreach ($resources->hosting_size_policy as $environment => $sizes) {
                if (! in_array($environment, ResourcePlans::ENVIRONMENTS, true) || ! is_object($sizes)
                    || count(get_object_vars($sizes)) < 1 || count(get_object_vars($sizes)) > 50) {
                    throw new RuntimeException;
                }
                foreach ($sizes as $id => $rule) {
                    if (! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', (string) $id)
                        || ! $this->hasFields($rule, ['max_environments', 'resources'])
                        || ! is_int($rule->max_environments) || $rule->max_environments < 0 || $rule->max_environments > 1000000
                        || ! is_object($rule->resources)) {
                        throw new RuntimeException;
                    }
                    $allocation = array_map(fn ($value) => is_object($value) ? (array) $value : $value, (array) $rule->resources);
                    if (! ResourcePlans::valid([$environment => $allocation])) {
                        throw new RuntimeException;
                    }
                }
            }

            return ['policy' => $policy, 'profile' => $profile, 'releases' => $releases];
        } catch (JsonException|RuntimeException) {
            throw new RuntimeException('The recorded installation policy is unavailable or invalid.', 409);
        }
    }

    /**
     * Require an object with exactly the expected fields.
     *
     * @param  mixed  $value  Decoded JSON value.
     * @param  array<int, string>  $fields  Required fields.
     * @return bool Whether the object matches.
     */
    private function hasFields(mixed $value, array $fields): bool
    {
        if (! is_object($value)) {
            return false;
        }
        $actual = array_keys(get_object_vars($value));

        return count($actual) === count($fields) && array_diff($actual, $fields) === [];
    }
}
