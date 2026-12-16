<?php

namespace MM\Aeris\Portal\Controllers;

use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Workers\Models\WorkerConnection;

class ManagementDashboardController extends Controller
{
    /**
     * Show the management dashboard and integration setup status.
     *
     * @return View
     */
    public function show(): View
    {
        $settings = PortalSetting::current();
        $showSetup = $settings->setup_completed_at === null && ! WorkerConnection::query()->exists();
        $cloudflare = Integration::where('provider', 'cloudflare')->first();
        $cloudflareSettings = $cloudflare?->settings ?? [];

        return view('aeris::dashboard.index', [
            'cloudflareConnected' => $cloudflare?->connected() === true,
            'cloudflareZoneVerified' => filled($cloudflareSettings['zone_id'] ?? null)
                && ($cloudflareSettings['zone_verified'] ?? ($cloudflareSettings['domains_enabled'] ?? $cloudflare?->enabled ?? false)) === true,
            'cloudflareDomainsEnabled' => $cloudflare?->enabled === true && ($cloudflareSettings['domains_enabled'] ?? true) === true
                && ! ($cloudflareSettings['cleanup_pending'] ?? false),
            'customerServicesEnabled' => (bool) $settings->customer_portals_enabled,
            'showSetup' => $showSetup,
            'stripeConfigured' => $settings->customer_portals_enabled && app(Stripe::class)->configured(),
            'wordpressHostingEnabled' => app(Features::class)->enabled('aeris.wordpress-hosting'),
        ]);
    }
}
