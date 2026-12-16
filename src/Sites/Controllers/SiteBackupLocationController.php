<?php

namespace MM\Aeris\Sites\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareSettingsLock;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\SiteBackupLocation;
use MM\Aeris\Support\Copy;

class SiteBackupLocationController extends Controller
{
    /**
     * Change the destination of an authorized organization's site.
     *
     * @param  Request  $request  Validated operator request.
     * @param  string  $organization  Authorized organization identifier.
     * @param  string  $site  Site identifier within the organization.
     * @param  OrganizationAccess  $access  Organization access checks.
     * @param  SiteBackupLocation  $locations  Location validation.
     * @return RedirectResponse The updated site page.
     */
    public function organization(Request $request, string $organization, string $site, OrganizationAccess $access, SiteBackupLocation $locations): RedirectResponse
    {
        $org = $access->lockForManagement($organization, $access->actor($request));
        $org->sites()->findOrFail($site);
        $request->validate(['backup_location' => ['required', 'string']]);
        app(CloudflareSettingsLock::class)->transaction(function () use ($request, $organization, $site, $access, $locations): void {
            $location = $locations->forPersistence($request->all());
            $org = $access->lockForManagement($organization, $access->actor($request));
            $org->sites()->lockForUpdate()->findOrFail($site)->update(['backup_location' => $location]);
        });

        return back()->with('status', Copy::text('forms.sites.backup-location.saved'));
    }
}
