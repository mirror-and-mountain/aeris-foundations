<?php

namespace MM\Aeris\Integrations\Cloudflare\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareStatus;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareTunnelManager;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use RuntimeException;

class CloudflareTunnelController extends Controller
{
    /**
     * Read the saved tunnel's provider status without changing it.
     *
     * @param  WorkerConnection  $worker
     * @param  CloudflareStatus  $cloudflare
     * @return RedirectResponse
     */
    public function check(WorkerConnection $worker, CloudflareStatus $cloudflare): RedirectResponse
    {
        $record = $worker->cloudflareTunnel()->where('state', 'recorded')->whereNotNull('remote_id')->firstOrFail();
        try {
            $result = $cloudflare->tunnel($record->remote_id, $record->account_id);
            if ($result['name'] !== $record->name) {
                throw new RuntimeException(Copy::text('messages.cloudflare.tunnels.actions.cloudflare-returned-a-different-tunnel-inspect-the'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.shared.runtime.tunnel-check', ['name' => $record->name, 'status' => $result['status']]));
    }

    /**
     * Create a tunnel resource without deploying a connector or routes.
     *
     * @param  int  $worker
     * @param  CloudflareTunnelManager  $manager
     * @return RedirectResponse
     */
    public function store(int $worker, CloudflareTunnelManager $manager): RedirectResponse
    {
        abort_unless(app(CloudflareApi::class)->provisioningEnabled(), 404);
        try {
            $manager->create($worker);
        } catch (CloudflareOperationException $exception) {
            return back()->withErrors(['worker' => $exception->getMessage().' If a reservation was created, it has been retained.']);
        }

        return back()->with('status', Copy::text('messages.cloudflare.tunnels.actions.cloudflare-tunnel-recorded-no-connector-dns-or'));
    }

    /**
     * Delete a known tunnel after explicit confirmation.
     *
     * @param  Request  $request
     * @param  int  $worker
     * @param  CloudflareTunnelManager  $manager
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $worker, CloudflareTunnelManager $manager): RedirectResponse
    {
        abort_unless(app(CloudflareApi::class)->provisioningEnabled(), 404);
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        try {
            $manager->delete($worker, $data['confirmation']);
        } catch (CloudflareOperationException $exception) {
            return back()->withErrors(['worker' => $exception->getMessage().' If the operation started, the reservation has been retained.']);
        }

        return back()->with('status', Copy::text('messages.cloudflare.tunnels.actions.cloudflare-tunnel-deleted-dns-was-not-changed'));
    }

    /**
     * Release a tunnel reservation without changing Cloudflare.
     *
     * @param  Request  $request
     * @param  int  $worker
     * @param  CloudflareTunnelManager  $manager
     * @return RedirectResponse
     */
    public function release(Request $request, int $worker, CloudflareTunnelManager $manager): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        $manager->release($worker, $data['confirmation']);

        return back()->with('status', Copy::text('messages.cloudflare.tunnels.actions.tunnel-reservation-released-cloudflare-and-dns-were'));
    }
}
