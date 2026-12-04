<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CloudflareApi;
use MM\Aeris\Services\CloudflareOperationException;
use MM\Aeris\Services\CloudflareStatus;
use MM\Aeris\Services\CloudflareTunnelManager;
use MM\Aeris\Support\Copy;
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
                throw new RuntimeException(Copy::text('messages.cloudflare-tunnel-controller.cloudflare-returned-a-different-tunnel-inspect-the-18cb6c4'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.runtime.tunnel-check', ['name' => $record->name, 'status' => $result['status']]));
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

        return back()->with('status', Copy::text('messages.cloudflare-tunnel-controller.cloudflare-tunnel-recorded-no-connector-dns-or-3edbc62'));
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

        return back()->with('status', Copy::text('messages.cloudflare-tunnel-controller.cloudflare-tunnel-deleted-dns-was-not-changed-6b75a9b'));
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

        return back()->with('status', Copy::text('messages.cloudflare-tunnel-controller.tunnel-reservation-released-cloudflare-and-dns-were-69cdda4'));
    }
}
