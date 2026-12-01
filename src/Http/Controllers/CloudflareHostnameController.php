<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\Models\Organization;
use MM\Aeris\Services\CloudflareApi;
use MM\Aeris\Services\CloudflareHostnameManager;
use MM\Aeris\Services\CloudflareOperationException;
use MM\Aeris\Services\CloudflareStatus;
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
                throw new RuntimeException('Cloudflare returned a different hostname. Inspect the resource before proceeding.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['domain' => $exception->getMessage()]);
        }

        return back()->with('status', "Cloudflare check for {$claim->hostname}: hostname {$result['status']}; certificate {$result['certificate']}. This does not verify DNS or site routing.");
    }

    /**
     * Request a custom hostname for a verified organization domain.
     *
     * @param  int  $organization
     * @param  int  $domain
     * @param  CloudflareHostnameManager  $manager
     * @return RedirectResponse
     */
    public function store(int $organization, int $domain, CloudflareHostnameManager $manager): RedirectResponse
    {
        abort_unless(app(CloudflareApi::class)->provisioningEnabled(), 404);
        try {
            $manager->create($organization, $domain);
        } catch (CloudflareOperationException $exception) {
            return back()->withErrors(['domain' => $exception->getMessage().' If a reservation was created, it has been retained.']);
        }

        return back()->with('status', 'Cloudflare hostname recorded. Configure and verify DNS, certificate and origin routing separately.');
    }

    /**
     * Delete a known Cloudflare custom hostname after confirmation.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $domain
     * @param  CloudflareHostnameManager  $manager
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $organization, int $domain, CloudflareHostnameManager $manager): RedirectResponse
    {
        abort_unless(app(CloudflareApi::class)->provisioningEnabled(), 404);
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        try {
            $manager->delete($organization, $domain, $data['confirmation']);
        } catch (CloudflareOperationException $exception) {
            return back()->withErrors(['domain' => $exception->getMessage().' If the operation started, the reservation has been retained.']);
        }

        return back()->with('status', 'Cloudflare hostname deleted. DNS was not changed.');
    }

    /**
     * Release a portal reservation after an operator checks Cloudflare.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $domain
     * @param  CloudflareHostnameManager  $manager
     * @return RedirectResponse
     */
    public function release(Request $request, int $organization, int $domain, CloudflareHostnameManager $manager): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        $manager->release($organization, $domain, $data['confirmation']);

        return back()->with('status', 'Reservation released. Cloudflare and DNS were not changed.');
    }
}
