<?php

namespace MM\Aeris\Portal\Controllers;

use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareZones;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Integrations\Umami\Services\Umami;

class ManagementDashboardController extends Controller
{
    /**
     * Show the management dashboard and integration setup status.
     *
     * @return View
     */
    public function show(): View
    {
        $providers = ['cloudflare', 'stripe', 'github', 'umami'];
        $connections = Integration::whereIn('provider', $providers)->get()->keyBy('provider');

        return view('aeris::dashboard.index', [
            'hostingZoneReady' => app(CloudflareZones::class)->ready(),
            'integrations' => collect($providers)->mapWithKeys(fn (string $provider): array => [
                $provider => match ($provider) {
                    'stripe' => app(Stripe::class)->configured(),
                    'umami' => app(Umami::class)->configured(),
                    default => $connections->get($provider)?->connected() === true,
                },
            ]),
        ]);
    }
}
