<?php

namespace MM\Aeris\Workers\Services;

class ProvisioningRelease
{
    /**
     * Check the complete release selection accepted by the installer and connector.
     *
     * @param  mixed  $selection  Untrusted profile or recorded release selection.
     * @return bool Whether all release identities are valid.
     */
    public static function valid(mixed $selection): bool
    {
        if (! is_array($selection) || count($selection) !== 3
            || array_diff(array_keys($selection), ['worker_version', 'runtime_version', 'runtime_reference'])) {
            return false;
        }
        foreach (['worker_version', 'runtime_version'] as $field) {
            if (! is_string($selection[$field] ?? null) || ! WorkerVersion::valid($selection[$field])
                || ! WorkerBundle::validVersion($selection[$field])) {
                return false;
            }
        }

        return is_string($selection['runtime_reference'] ?? null)
            && preg_match('#\Aghcr\.io/mirror-and-mountain/aeris-worker-release@sha256:[a-f0-9]{64}\z#', $selection['runtime_reference']) === 1;
    }
}
