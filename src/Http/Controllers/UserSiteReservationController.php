<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\Organization;
use MM\Aeris\Services\OrganizationAccess;

class UserSiteReservationController extends Controller
{
    /**
     * Clear an uncertain lifecycle operation only after management inspection.
     *
     * @param  Request  $request  The confirmed inspection.
     * @param  Organization  $organization  The scoped organization.
     * @param  int  $site  The logical site identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @return RedirectResponse The recovery result.
     */
    public function releaseAction(Request $request, Organization $organization, int $site, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        DB::transaction(function () use ($organization, $site, $access, $data): void {
            $organization = $access->lockForManagement($organization->id, null);
            $site = $organization->sites()->lockForUpdate()->findOrFail($site);
            if ($site->slug !== $data['confirmation']) {
                throw ValidationException::withMessages(['confirmation' => 'Enter the site slug to clear the operation.']);
            }
            $environment = $site->developmentEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless($environment->worker_claim_confirmed
                && ! $environment->worker_deletion_pending && $environment->worker_action_pending !== null
                && $environment->worker_action_pending !== 'address', 409);
            abort_if(str_starts_with($environment->worker_action_pending, 'recovery:'), 409, 'Use the site recovery controls; this operation covers the whole site.');
            $environment->update([
                'worker_action_pending' => null,
                'status' => 'unknown',
                'error' => 'The operation was reviewed. Refresh worker status before taking further action.',
                'status_revision' => $environment->status_revision + 1,
            ]);
        });

        return back()->with('status', 'Operation cleared. No worker data or DNS was changed; refresh the worker status.');
    }

    /**
     * Release an uncertain reservation after management has inspected the worker.
     *
     * @param  Request  $request  The confirmed inspection.
     * @param  Organization  $organization  The scoped organization.
     * @param  int  $site  The logical site identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @return RedirectResponse The organization site listing.
     */
    public function destroy(Request $request, Organization $organization, int $site, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        DB::transaction(function () use ($organization, $site, $access, $data): void {
            $organization = $access->lockForManagement($organization->id, null);
            $site = $organization->sites()->lockForUpdate()->findOrFail($site);
            if ($site->slug !== $data['confirmation']) {
                throw ValidationException::withMessages(['confirmation' => 'Enter the site slug to release the reservation.']);
            }
            $environment = $site->developmentEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless((! $environment->worker_claim_confirmed || $environment->worker_deletion_pending)
                && $site->environments()->count() === 1, 409);
            if ($site->organizationDomain()->first()?->cloudflareHostname()->exists()
                || CloudflareRoute::where('site_environment_id', $environment->id)->exists()) {
                throw ValidationException::withMessages(['site' => 'Resolve the Cloudflare hostname before releasing the site reservation.']);
            }
            $environment->deleteOrFail();
            $site->deleteOrFail();
        });

        return redirect()->route('organizations.show', $organization)->with('status', 'Site reservation released. No worker data or DNS was changed.');
    }
}
