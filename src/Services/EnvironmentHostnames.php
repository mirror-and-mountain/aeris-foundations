<?php

namespace MM\Aeris\Services;

use InvalidArgumentException;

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
            throw new InvalidArgumentException('A valid base domain and DNS-compatible site slug are required.');
        }
        $prefix = match ($environment) {
            'development' => 'dev-',
            'staging' => 'stage-',
            'production' => '',
            default => throw new InvalidArgumentException('Unsupported environment name.'),
        };
        $hostname = $prefix.$siteSlug.'.'.$baseDomain;
        if (strlen($prefix.$siteSlug) > 63 || strlen($hostname) > 253) {
            throw new InvalidArgumentException('The generated hostname is too long.');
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
