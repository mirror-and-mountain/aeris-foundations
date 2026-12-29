<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Copy;

class CloudflareZones
{
    public function __construct(private CloudflareApi $api) {}

    public function records(?Integration $integration): array
    {
        $settings = $integration?->settings ?? [];
        if (isset($settings['hosting_zones'])) {
            return $settings['hosting_zones'];
        }

        $id = $settings['zone_id'] ?? null;

        return filled($id) && filled($settings['zone_name'] ?? null) ? [$id => [
            'name' => $settings['zone_name'],
            'verified' => (bool) ($settings['zone_verified'] ?? $settings['domains_enabled'] ?? $integration->enabled),
            'active' => (bool) ($settings['domains_enabled'] ?? $integration->enabled),
            'dns_verified' => false,
        ]] : [];
    }

    public function options(?Integration $integration = null): array
    {
        $integration ??= Integration::where('provider', 'cloudflare')->first();

        $options = [];
        foreach ($this->records($integration) as $id => $zone) {
            if ($zone['active'] && $zone['verified']) {
                $options[$id] = $zone['name'];
            }
        }

        return $options;
    }

    public function defaultId(?Integration $integration = null): ?string
    {
        $integration ??= Integration::where('provider', 'cloudflare')->first();
        $settings = $integration?->settings ?? [];
        $id = array_key_exists('hosting_zones', $settings) ? ($settings['default_hosting_zone_id'] ?? null) : ($settings['zone_id'] ?? null);

        return isset($this->options($integration)[$id]) ? $id : null;
    }

    public function ready(): bool
    {
        return $this->api->automaticDomains() && $this->defaultId() !== null;
    }

    public function name(string $id): ?string
    {
        return $this->records(Integration::where('provider', 'cloudflare')->first())[$id]['name'] ?? null;
    }

    public function select(?string $id): ?string
    {
        if ($id === null) {
            $integration = Integration::where('provider', 'cloudflare')->first();
            $default = $this->defaultId($integration);
            if ($default !== null || ! isset($integration?->settings['hosting_zones'])) {
                return $default;
            }
        }

        if (! isset($this->options()[$id])) {
            throw ValidationException::withMessages(['cloudflare_zone_id' => Copy::text('pages.integrations.cloudflare.hosting-zones.unavailable')]);
        }

        return $id;
    }

    public function test(Integration $integration, string $id, #[\SensitiveParameter] ?string $token, bool $useMainToken): void
    {
        $settings = $integration->settings ?? [];
        $credentials = $integration->credentials ?? [];
        $token = $useMainToken ? ($credentials['token'] ?? null) : ($token ?? $credentials['zone_tokens'][$id] ?? $credentials['token'] ?? null);
        if (! is_string($token) || $token === '') {
            throw new CloudflareOperationException(Copy::text('pages.integrations.cloudflare.hosting-zones.missing-token'));
        }
        $name = $this->api->zoneName($settings['account_id'] ?? '', $id, $token, requireActive: true);
        $probe = '_aeris-zone-check-'.Str::lower(Str::random(24)).'.'.$name;
        $this->api->probeDnsWrite($id, $probe, $token);

        $zones = $this->records($integration);
        $zones[$id] = ['name' => $name, 'verified' => true, 'active' => $zones[$id]['active'] ?? false, 'dns_verified' => true];
        if ($token !== ($credentials['token'] ?? null)) {
            $credentials['zone_tokens'][$id] = $token;
        } else {
            unset($credentials['zone_tokens'][$id]);
        }
        $integration->fill(['credentials' => $credentials, 'settings' => array_replace($settings, [
            'hosting_zones' => $zones, 'default_hosting_zone_id' => $this->defaultId($integration),
        ])])->saveOrFail();
    }

    /**
     * Zones referenced by sites, routes, tunnels, hostnames or unfulfilled site requests cannot be removed.
     *
     * @return array<int, string>
     */
    public function inUse(?Integration $integration): array
    {
        $ids = array_keys($this->records($integration));
        if ($ids === []) {
            return [];
        }
        $primary = $integration?->settings['zone_id'] ?? null;
        $pending = PortalSiteRequest::query()->whereNull('site_id')->whereNotIn('status', ['cancelled', 'expired', 'superseded'])
            ->pluck('plan_snapshot')->map(fn ($terms) => $terms['cloudflare_zone_id'] ?? null);

        return array_values(array_filter($ids, fn (string $id): bool => Site::query()->where('cloudflare_zone_id', $id)->exists()
            || ($id === $primary && Site::query()->whereNull('cloudflare_zone_id')->exists())
            || CloudflareRoute::query()->where('zone_id', $id)->exists()
            || CloudflareDeployment::query()->where('zone_id', $id)->exists()
            || CloudflareHostname::query()->where('zone_id', $id)->exists()
            || CloudflareSSHHostname::query()->where('zone_id', $id)->exists()
            || $pending->contains($id)));
    }

    public function remove(Integration $integration, string $id): void
    {
        $settings = $integration->settings ?? [];
        $zones = $this->records($integration);
        if (! isset($zones[$id]) || in_array($id, $this->inUse($integration), true)) {
            throw ValidationException::withMessages(['zone_id' => Copy::text('pages.integrations.cloudflare.hosting-zones.in-use')]);
        }
        $default = $this->defaultId($integration);
        unset($zones[$id]);
        $credentials = $integration->credentials ?? [];
        unset($credentials['zone_tokens'][$id]);

        if (($settings['zone_id'] ?? null) === $id) {
            $next = collect($zones)->filter(fn (array $zone): bool => $zone['active'] && $zone['verified'])->keys()
                ->sortBy(fn (string $key): int => $key === $default ? 0 : 1)->first();
            $settings = array_replace($settings, $next === null
                ? ['zone_id' => null, 'zone_name' => null, 'zone_verified' => false, 'base_domain' => null]
                : ['zone_id' => $next, 'zone_name' => $zones[$next]['name'], 'zone_verified' => true, 'base_domain' => $zones[$next]['name']]);
        }
        $settings['hosting_zones'] = $zones;
        $settings['default_hosting_zone_id'] = $default === $id ? null : $default;
        $integration->fill(['credentials' => $credentials, 'settings' => $settings])->saveOrFail();
    }

    public function change(Integration $integration, string $id, string $action): void
    {
        $settings = $integration->settings ?? [];
        $zones = $this->records($integration);
        if (! isset($zones[$id]) || ($action === 'activate' && ! ($zones[$id]['dns_verified'] ?? false))
            || ($action === 'default' && (! $zones[$id]['active'] || ! $zones[$id]['verified']))) {
            throw ValidationException::withMessages(['zone_id' => Copy::text('pages.integrations.cloudflare.hosting-zones.unavailable')]);
        }
        $default = $this->defaultId($integration);
        if ($action !== 'default') {
            $zones[$id]['active'] = $action === 'activate';
        }

        if ($action === 'activate' && ! filled($settings['zone_id'] ?? null)) {
            $settings = array_replace($settings, [
                'zone_id' => $id, 'zone_name' => $zones[$id]['name'], 'zone_verified' => true,
                'base_domain' => $zones[$id]['name'], 'instance_id' => $settings['instance_id'] ?? (string) Str::uuid(),
            ]);
        }
        if ($action === 'activate') {
            $settings['domains_enabled'] = true;
            $settings['automatic_domains'] = true;
        }
        $settings['default_hosting_zone_id'] = match (true) {
            $action === 'default', $action === 'activate' && $default === null => $id,
            $action === 'deactivate' && $id === $default => null,
            default => $default,
        };
        $settings['hosting_zones'] = $zones;
        $integration->fill(['enabled' => $integration->enabled || $action === 'activate', 'settings' => $settings])->saveOrFail();
    }
}
