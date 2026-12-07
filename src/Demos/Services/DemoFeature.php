<?php

namespace MM\Aeris\Demos\Services;

use Illuminate\Validation\ValidationException;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Sites\Services\EnvironmentHostnames;
use MM\Aeris\Support\Copy;

class DemoFeature
{
    /**
     * Require connected, verified Cloudflare domains and tunnel credentials.
     *
     * @return void
     */
    public function assertCloudflareReady(): void
    {
        $api = app(CloudflareApi::class);
        $integration = Integration::where('provider', 'cloudflare')->first();
        if (! $api->automaticDomains() || ($integration?->settings['zone_verified'] ?? false) !== true) {
            throw ValidationException::withMessages(['demo_site_enabled' => Copy::text('pages.settings.edit.demo-site-requirements')]);
        }
        try {
            $api->token();
            $api->token(true);
            $api->identifier($api->setting('account_id'), '/\A[a-f0-9]{32}\z/i');
            $api->identifier($api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i');
            $zone = $api->setting('zone_name');
            if (! is_string($zone) || ! app(EnvironmentHostnames::class)->validBaseDomain($zone)) {
                throw new CloudflareOperationException('Invalid Cloudflare zone.');
            }
        } catch (CloudflareOperationException) {
            throw ValidationException::withMessages(['demo_site_enabled' => Copy::text('pages.settings.edit.demo-site-requirements')]);
        }
    }
}
