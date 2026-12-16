<?php

namespace MM\Aeris\Organizations\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Support\Copy;

class OrganizationSiteReservationController extends Controller
{
    /**
     * Clear an uncertain lifecycle operation only after management inspection.
     *
     * @param  Request  $request  The confirmed inspection.
     * @param  Organization  $organization  The scoped organization.
     * @param  string  $site  The logical site identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @return RedirectResponse The recovery result.
     */
    public function releaseAction(Request $request, Organization $organization, string $site, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        DB::transaction(function () use ($organization, $site, $access, $data): void {
            $organization = $access->lockForManagement($organization->id, null);
            $site = $organization->sites()->lockForUpdate()->findOrFail($site);
            if ($site->slug !== $data['confirmation']) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.users.site-reservations.enter-the-site-slug-to-clear-the')]);
            }
            $environment = $site->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless($environment->worker_claim_confirmed
                && ! $environment->worker_deletion_pending && $environment->worker_action_pending !== null
                && $environment->worker_action_pending !== 'address', 409);
            abort_if(str_starts_with($environment->worker_action_pending, 'recovery:'), 409, Copy::text('messages.shared.guards.use-the-site-recovery-controls-this-operation'));
            abort_if(str_starts_with($environment->worker_action_pending, 'runtime:'), 409, Copy::text('messages.shared.guards.use-the-site-operation-controls-this-operation'));
            $environment->update([
                'worker_action_pending' => null,
                'status' => 'unknown',
                'error' => Copy::text('messages.users.site-reservations.the-operation-was-reviewed-refresh-worker-status'),
                'status_revision' => $environment->status_revision + 1,
            ]);
        });

        return back()->with('status', Copy::text('messages.users.site-reservations.operation-cleared-no-worker-data-or-dns'));
    }

    /**
     * Release an uncertain reservation after management has inspected the worker.
     *
     * @param  Request  $request  The confirmed inspection.
     * @param  Organization  $organization  The scoped organization.
     * @param  string  $site  The logical site identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @return RedirectResponse The organization site listing.
     */
    public function destroy(Request $request, Organization $organization, string $site, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        DB::transaction(function () use ($organization, $site, $access, $data): void {
            $organization = $access->lockForManagement($organization->id, null);
            $site = $organization->sites()->lockForUpdate()->findOrFail($site);
            if ($site->slug !== $data['confirmation']) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.users.site-reservations.enter-the-site-slug-to-release-the')]);
            }
            $environment = $site->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless((! $environment->worker_claim_confirmed || $environment->worker_deletion_pending)
                && $site->environments()->count() === 1, 409);
            if ($site->organizationDomain()->first()?->cloudflareHostname()->exists()
                || CloudflareRoute::where('site_environment_id', $environment->id)->exists()) {
                throw ValidationException::withMessages(['site' => Copy::text('messages.users.site-reservations.resolve-the-cloudflare-hostname-before-releasing-the')]);
            }
            $environment->deleteOrFail();
            $site->deleteOrFail();
        });

        return redirect()->route('organizations.show', $organization)->with('status', Copy::text('messages.users.site-reservations.site-reservation-released-no-worker-data-or'));
    }
}
