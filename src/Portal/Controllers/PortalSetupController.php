<?php

namespace MM\Aeris\Portal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;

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

        return view('aeris::setup.index', [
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
            'setup_completed_at' => now(),
        ]], ['id'], ['setup_completed_at']);

        return redirect()->route('sites.index')->with('status', Copy::text('messages.shared.setup.setup-guide-closed-you-can-reopen-it'));
    }
}
