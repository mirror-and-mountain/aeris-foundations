<?php

namespace MM\Aeris\Integrations\Cloudflare\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareHostnameManager;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareStatus;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Copy;
use RuntimeException;

class CloudflareHostnameController extends Controller
{
    /**
     * Read the saved hostname's provider status without changing it.
     *
     * @param  Organization  $organization
     * @param  int  $domain
     * @param  CloudflareStatus  $cloudflare
     * @return RedirectResponse
     */
    public function check(Organization $organization, int $domain, CloudflareStatus $cloudflare): RedirectResponse
    {
        $claim = $organization->domains()->findOrFail($domain);
        $record = $claim->cloudflareHostname()->where('state', 'recorded')->whereNotNull('remote_id')->firstOrFail();
        try {
            $result = $cloudflare->hostname($record->remote_id, $record->zone_id);
            if ($result['hostname'] !== $claim->hostname) {
                throw new RuntimeException(Copy::text('messages.cloudflare.hostnames.actions.cloudflare-returned-a-different-hostname-inspect-the'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['domain' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.shared.runtime.hostname-check', [
            'hostname' => $claim->hostname, 'status' => $result['status'], 'certificate' => $result['certificate'],
        ]));
    }

    /**
     * Request a custom hostname for a verified organization domain.
     *
     * @param  string  $organization
     * @param  int  $domain
     * @param  CloudflareHostnameManager  $manager
     * @return RedirectResponse
     */
    public function store(string $organization, int $domain, CloudflareHostnameManager $manager): RedirectResponse
    {
        abort_unless(app(CloudflareApi::class)->provisioningEnabled(), 404);
        try {
            $manager->create($organization, $domain);
        } catch (CloudflareOperationException $exception) {
            return back()->withErrors(['domain' => $exception->getMessage().' If a reservation was created, it has been retained.']);
        }

        return back()->with('status', Copy::text('messages.cloudflare.hostnames.actions.cloudflare-hostname-recorded-configure-and-verify-dns'));
    }

    /**
     * Delete a known Cloudflare custom hostname after confirmation.
     *
     * @param  Request  $request
     * @param  string  $organization
     * @param  int  $domain
     * @param  CloudflareHostnameManager  $manager
     * @return RedirectResponse
     */
    public function destroy(Request $request, string $organization, int $domain, CloudflareHostnameManager $manager): RedirectResponse
    {
        abort_unless(app(CloudflareApi::class)->provisioningEnabled(), 404);
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        try {
            $manager->delete($organization, $domain, $data['confirmation']);
        } catch (CloudflareOperationException $exception) {
            return back()->withErrors(['domain' => $exception->getMessage().' If the operation started, the reservation has been retained.']);
        }

        return back()->with('status', Copy::text('messages.cloudflare.hostnames.actions.cloudflare-hostname-deleted-dns-was-not-changed'));
    }

    /**
     * Release a portal reservation after an operator checks Cloudflare.
     *
     * @param  Request  $request
     * @param  string  $organization
     * @param  int  $domain
     * @param  CloudflareHostnameManager  $manager
     * @return RedirectResponse
     */
    public function release(Request $request, string $organization, int $domain, CloudflareHostnameManager $manager): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        $manager->release($organization, $domain, $data['confirmation']);

        return back()->with('status', Copy::text('messages.cloudflare.hostnames.actions.reservation-released-cloudflare-and-dns-were-not'));
    }
}
