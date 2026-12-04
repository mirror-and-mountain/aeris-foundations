<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\Models\Integration;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Support\Copy;

class PortalSetupController extends Controller
{
    /**
     * Show the optional setup guide without modifying existing connections.
     *
     * @param  Request  $request  The management request.
     * @return View The selected setup step.
     */
    public function show(Request $request): View
    {
        $data = $request->validate(['step' => ['nullable', 'in:worker,domains']]);

        return view('aeris::management.setup', [
            'step' => $data['step'] ?? 'worker',
            'hasWorker' => WorkerConnection::query()->exists(),
            'cloudflareEnabled' => Integration::query()->where('provider', 'cloudflare')->where('enabled', true)->exists(),
        ]);
    }

    /**
     * Dismiss the introduction without changing workers or integrations.
     *
     * @return RedirectResponse The management dashboard.
     */
    public function finish(): RedirectResponse
    {
        $defaults = PortalSetting::current();
        PortalSetting::query()->upsert([[
            'id' => 1,
            'portal_name' => $defaults->portal_name,
            'palette' => $defaults->palette,
            'setup_completed_at' => now(),
        ]], ['id'], ['setup_completed_at']);

        return redirect()->route('sites.index')->with('status', Copy::text('messages.portal-setup-controller.setup-guide-closed-you-can-reopen-it-e0190c0'));
    }
}
