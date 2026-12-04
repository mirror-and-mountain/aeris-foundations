<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\Organization;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Support\Copy;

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
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.user-site-reservation-controller.enter-the-site-slug-to-clear-the-9c790bc')]);
            }
            $environment = $site->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless($environment->worker_claim_confirmed
                && ! $environment->worker_deletion_pending && $environment->worker_action_pending !== null
                && $environment->worker_action_pending !== 'address', 409);
            abort_if(str_starts_with($environment->worker_action_pending, 'recovery:'), 409, Copy::text('messages.guards.use-the-site-recovery-controls-this-operation-c349acc'));
            $environment->update([
                'worker_action_pending' => null,
                'status' => 'unknown',
                'error' => Copy::text('messages.user-site-reservation-controller.the-operation-was-reviewed-refresh-worker-status-abf6a53'),
                'status_revision' => $environment->status_revision + 1,
            ]);
        });

        return back()->with('status', Copy::text('messages.user-site-reservation-controller.operation-cleared-no-worker-data-or-dns-73103a7'));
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
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.user-site-reservation-controller.enter-the-site-slug-to-release-the-085b727')]);
            }
            $environment = $site->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless((! $environment->worker_claim_confirmed || $environment->worker_deletion_pending)
                && $site->environments()->count() === 1, 409);
            if ($site->organizationDomain()->first()?->cloudflareHostname()->exists()
                || CloudflareRoute::where('site_environment_id', $environment->id)->exists()) {
                throw ValidationException::withMessages(['site' => Copy::text('messages.user-site-reservation-controller.resolve-the-cloudflare-hostname-before-releasing-the-540249e')]);
            }
            $environment->deleteOrFail();
            $site->deleteOrFail();
        });

        return redirect()->route('organizations.show', $organization)->with('status', Copy::text('messages.user-site-reservation-controller.site-reservation-released-no-worker-data-or-914e7c4'));
    }
}
