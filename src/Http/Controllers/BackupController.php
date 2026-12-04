<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\SiteBackups;
use MM\Aeris\Support\Copy;
use RuntimeException;

class BackupController extends Controller
{
    /**
     * List retained backups within the portal user's organization visibility.
     *
     * @param  Request  $request  Authenticated portal request.
     * @return View Paginated backup inventory.
     */
    public function index(Request $request): View
    {
        $user = $request->user('management');
        $query = SiteBackup::query()->with('organization', 'site');
        if ($user->role === PortalRole::OrganizationManager) {
            $query->whereIn('organization_id', $user->organizationAssignments()->select('organization_id'));
        } elseif ($user->role === PortalRole::ViewOnly) {
            $query->whereNotNull('organization_id');
        }
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'environment' => ['nullable', Rule::in(['development', 'staging', 'production'])],
            'state' => ['nullable', Rule::in(['queued', 'running', 'transferring', 'ready', 'failed', 'unknown'])],
        ]);
        if ($search = trim($filters['q'] ?? '')) {
            $query->where(fn ($query) => $query->where('site_slug', 'like', '%'.$search.'%')
                ->orWhere('environment', 'like', '%'.$search.'%')
                ->orWhereHas('organization', fn ($organization) => $organization->where('name', 'like', '%'.$search.'%')));
        }
        foreach (['environment', 'state'] as $filter) {
            if ($value = $filters[$filter] ?? null) {
                $query->where($filter, $value);
            }
        }

        return view('aeris::backups.index', [
            'backups' => $query->orderByDesc('created_at')->orderByDesc('id')->paginate(25)->withQueryString(),
        ]);
    }

    /**
     * Delete a completed backup after confirming its organization ownership.
     *
     * @param  Request  $request  Authenticated management request.
     * @param  SiteBackup  $backup  Selected backup.
     * @param  SiteBackups  $backups  Backup service.
     * @return RedirectResponse Deletion result.
     */
    public function destroy(Request $request, SiteBackup $backup, SiteBackups $backups): RedirectResponse
    {
        $user = $request->user('management');
        abort_unless($user->role === PortalRole::SuperAdmin
            || ($user->role === PortalRole::OrganizationManager && $backup->organization_id !== null
                && $user->organizationAssignments()->where('organization_id', $backup->organization_id)->lockForUpdate()->exists()), 404);

        return $this->delete($request, $backup, $backups, route('backups.index'));
    }

    /**
     * Delete a backup only through its authorized source site.
     *
     * @param  Request  $request  Scoped site request.
     * @param  SiteBackups  $backups  Backup service.
     * @param  OrganizationAccess  $access  Organization authorization.
     * @return RedirectResponse Deletion result on the site record.
     */
    public function destroyForSite(Request $request, SiteBackups $backups, OrganizationAccess $access): RedirectResponse
    {
        $organizationId = $request->route('organization');
        if ($organizationId !== null) {
            $organization = $access->lockForManagement((int) $organizationId, $access->actor($request));
            $site = $organization->sites()->findOrFail($request->route('site'));
        } else {
            abort_unless($request->user('management')?->role === PortalRole::SuperAdmin, 403);
            $site = Site::whereNull('organization_id')->findOrFail($request->route('site'));
        }
        $backup = SiteBackup::where('site_id', $site->id)->where('organization_id', $site->organization_id)
            ->findOrFail($request->route('backup'));
        $route = $organizationId === null ? 'sites.show'
            : ($request->routeIs('user.*') ? 'user.organizations.sites.show' : 'organizations.sites.show');
        $parameters = $organizationId === null ? ['site' => $site->id]
            : ['organization' => $organizationId, 'site' => $site->id];

        return $this->delete($request, $backup, $backups, route($route, $parameters).'#backups');
    }

    /**
     * Validate explicit confirmation and report deletion failures.
     *
     * @param  Request  $request  Authorized deletion request.
     * @param  SiteBackup  $backup  Authorized inventory entry.
     * @param  SiteBackups  $backups  Backup service.
     * @param  string  $returnUrl  Authorized return page.
     * @return RedirectResponse Deletion result.
     */
    private function delete(Request $request, SiteBackup $backup, SiteBackups $backups, string $returnUrl): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'in:delete']]);
        try {
            $backups->delete($backup);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['backup' => $exception->getMessage()]);
        }

        return redirect($returnUrl)->with('status', Copy::text('messages.backup-controller.backup-deleted-37ee581'));
    }
}
