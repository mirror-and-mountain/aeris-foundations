<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\Site;
use MM\Aeris\Services\AerisWorker;
use MM\Aeris\Services\CreateLocalSite;
use MM\Aeris\Services\LocalSiteOperations;
use MM\Aeris\Services\LocalSiteRegistry;
use RuntimeException;

class SiteController extends Controller
{
    /**
     * Display portal records and refresh their worker-managed status.
     *
     * @return View
     */
    public function index(): View
    {
        return view('aeris::sites.index');
    }

    /**
     * Show the local development-site creation form.
     *
     * @return View The enabled creation form.
     */
    public function create(): View
    {
        abort_unless(PortalSetting::current()->localSiteCreationEnabled(), 404);

        return view('aeris::sites.create');
    }

    /**
     * Show a local site record, including unconfirmed reservations.
     *
     * @param  Site  $site
     * @return View
     */
    public function show(Site $site): View
    {
        abort_unless($site->organization_id === null, 404);

        return view('aeris::sites.show', [
            'site' => $site->load('environments.workerConnection'),
            'backUrl' => route(PortalSetting::current()->organizationsEnabled() ? 'sites.local' : 'sites.index'),
            'localSite' => true,
        ]);
    }

    /**
     * Request provisioning without persisting the administrator password.
     *
     * @param  Request  $request
     * @param  CreateLocalSite  $creator
     * @param  AerisWorker  $worker
     * @param  LocalSiteRegistry  $registry
     * @return RedirectResponse
     */
    public function store(Request $request, CreateLocalSite $creator, AerisWorker $worker, LocalSiteRegistry $registry): RedirectResponse
    {
        $input = $request->all();
        $request->request->remove('theme_repository');
        if ($request->isJson()) {
            $request->json()->remove('theme_repository');
        }
        $creator->create($input, $worker, $registry);

        return $this->sitesRedirect()->with('status', 'Site provisioning has started.');
    }

    /**
     * Apply a non-destructive operation to a local development site.
     *
     * @param  Request  $request
     * @param  Site  $site
     * @param  LocalSiteOperations  $operations
     * @return RedirectResponse
     */
    public function lifecycle(Request $request, Site $site, LocalSiteOperations $operations): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['start', 'stop', 'remove'])]]);
        $operations->assertLocalSite($site);
        try {
            $operations->operate($site, $data['action']);
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->sitesRedirect()->withErrors(['worker' => $exception->getMessage()]);
        }

        return $this->sitesRedirect()->with('status', 'Site operation completed.');
    }

    /**
     * Show the irreversible deletion confirmation.
     *
     * @param  Site  $site
     * @param  LocalSiteOperations  $operations
     * @return View
     */
    public function confirmDelete(Site $site, LocalSiteOperations $operations): View
    {
        $operations->assertLocalSite($site);

        return view('aeris::sites.delete', ['site' => $site]);
    }

    /**
     * Delete worker data only after explicit confirmation, then remove local records.
     *
     * @param  Request  $request  The deletion confirmation.
     * @param  Site  $site  The authorized local site.
     * @param  LocalSiteOperations  $operations  The worker operations service.
     * @return RedirectResponse The deletion result.
     */
    public function destroy(Request $request, Site $site, LocalSiteOperations $operations): RedirectResponse
    {
        $operations->assertLocalSite($site);
        $data = $request->validate(['confirmation' => ['required', 'string', Rule::in([$site->slug])]]);
        $worker = $operations->workerFor($site);
        $snapshot = $site->developmentEnvironment;
        $revision = DB::transaction(function () use ($site, $snapshot, $operations): int {
            $current = Site::lockForUpdate()->findOrFail($site->id);
            $environment = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
            $current->setRelation('developmentEnvironment', $environment);
            $operations->assertLocalSite($current);
            abort_unless($current->environments()->count() === 1
                && $environment->id === $snapshot->id && $environment->status_revision === $snapshot->status_revision
                && $environment->worker_connection_id === $snapshot->worker_connection_id, 409);
            if (CloudflareRoute::where('site_environment_id', $environment->id)->exists()) {
                throw ValidationException::withMessages(['site' => 'Remove managed Cloudflare routes before deleting this site.']);
            }
            $environment->update(['worker_deletion_pending' => true, 'status_revision' => $environment->status_revision + 1]);

            return $environment->status_revision;
        });
        try {
            $worker->deleteSite($site->slug, $data['confirmation']);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $exception->getMessage()]);
        }

        DB::transaction(function () use ($site, $snapshot, $revision): void {
            $current = Site::lockForUpdate()->findOrFail($site->id);
            $environment = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless($current->environments()->count() === 1 && $environment->id === $snapshot->id
                && $environment->worker_deletion_pending && $environment->status_revision === $revision
                && $environment->worker_connection_id === $snapshot->worker_connection_id, 409);
            $environment->deleteOrFail();
            $current->deleteOrFail();
        });

        return $this->sitesRedirect()->with('status', 'Site and development data permanently deleted.');
    }

    /**
     * Release an uncertain reservation without contacting the worker.
     *
     * @param  Request  $request  The reservation confirmation.
     * @param  Site  $site  The authorized local site.
     * @return RedirectResponse The release result.
     */
    public function releaseReservation(Request $request, Site $site): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'string', Rule::in([$site->slug])]]);
        DB::transaction(function () use ($site): void {
            $site = Site::query()->lockForUpdate()->findOrFail($site->id);
            $environment = $site->developmentEnvironment;
            abort_unless($site->organization_id === null && $environment
                && ! $environment->worker_claim_confirmed, 404);
            abort_unless($site->environments()->count() === 1, 409);
            if (CloudflareRoute::where('site_environment_id', $environment->id)->exists()) {
                throw ValidationException::withMessages(['site' => 'Remove managed Cloudflare routes before releasing this reservation.']);
            }
            $environment->delete();
            if (! $site->environments()->exists()) {
                $site->delete();
            }
        });

        return $this->sitesRedirect()->with('status', 'Reservation released. No worker data was changed.');
    }

    /**
     * Return to local sites without changing the existing local-mode URL.
     *
     * @return RedirectResponse
     */
    private function sitesRedirect(): RedirectResponse
    {
        return redirect()->route(PortalSetting::current()->organizationsEnabled() ? 'sites.local' : 'sites.index');
    }
}
