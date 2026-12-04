<?php

namespace MM\Aeris\Services;

use InvalidArgumentException;
use MM\Aeris\Support\Copy;

class EnvironmentHostnames
{
    /**
     * Validate an ASCII DNS name with at least two labels.
     *
     * @param  string  $domain
     * @return bool
     */
    public function validBaseDomain(string $domain): bool
    {
        if (strlen($domain) > 253 || substr_count($domain, '.') < 1) {
            return false;
        }

        return $this->validLabels($domain);
    }

    /**
     * Generate the default hostname for a named environment.
     *
     * @param  string  $siteSlug
     * @param  string  $environment
     * @param  string  $baseDomain
     * @return string
     */
    public function forSite(string $siteSlug, string $environment, string $baseDomain): string
    {
        if (! $this->validBaseDomain($baseDomain) || ! $this->validLabels($siteSlug) || str_contains($siteSlug, '.')) {
            throw new InvalidArgumentException(Copy::text('messages.environment-hostnames.a-valid-base-domain-and-dns-compatible-5768ab6'));
        }
        $suffix = match ($environment) {
            'development' => '-dev',
            'staging' => '-stage',
            'production' => '',
            default => throw new InvalidArgumentException(Copy::text('messages.environment-hostnames.unsupported-environment-name-26e4424')),
        };
        $hostname = $siteSlug.$suffix.'.'.$baseDomain;
        if (strlen($siteSlug.$suffix) > 63 || strlen($hostname) > 253) {
            throw new InvalidArgumentException(Copy::text('messages.environment-hostnames.the-generated-hostname-is-too-long-7303d1b'));
        }

        return $hostname;
    }

    /**
     * Check each DNS label for lowercase ASCII characters and valid lengths.
     *
     * @param  string  $domain
     * @return bool
     */
    private function validLabels(string $domain): bool
    {
        foreach (explode('.', $domain) as $label) {
            if (strlen($label) > 63 || ! preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/', $label)) {
                return false;
            }
        }

        return true;
    }
}
