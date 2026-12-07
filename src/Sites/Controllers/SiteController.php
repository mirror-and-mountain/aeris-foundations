<?php

namespace MM\Aeris\Sites\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\CreateLocalSite;
use MM\Aeris\Sites\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Sites\Services\LocalSiteOperations;
use MM\Aeris\Sites\Services\LocalSiteRegistry;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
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
     * @param  LocalSiteRegistry  $registry
     * @return RedirectResponse
     */
    public function store(Request $request, CreateLocalSite $creator, LocalSiteRegistry $registry): RedirectResponse
    {
        $input = $request->all();
        $request->request->remove('theme_repository');
        if ($request->isJson()) {
            $request->json()->remove('theme_repository');
        }
        $creator->create($input, $registry);

        return $this->sitesRedirect()->with('status', Copy::text('messages.sites.management.site-provisioning-has-started'));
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

        return $this->sitesRedirect()->with('status', Copy::text('messages.sites.management.site-operation-completed'));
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
     * @return RedirectResponse|JsonResponse The deletion result.
     */
    public function destroy(Request $request, Site $site, LocalSiteOperations $operations): RedirectResponse|JsonResponse
    {
        $operations->assertLocalSite($site);
        $data = $request->validate(['confirmation' => ['required', 'string', Rule::in([$site->slug])]]);
        $worker = $operations->workerFor($site);
        $snapshot = $site->rootEnvironment;
        app(SiteEnvironmentOperations::class)->assertSyncIdle($site);
        $fence = 'cleanup:'.Str::uuid();
        DB::transaction(function () use ($site, $snapshot, $operations, $fence): void {
            $current = Site::lockForUpdate()->findOrFail($site->id);
            $environment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
            $current->setRelation('rootEnvironment', $environment);
            $operations->assertLocalSite($current);
            abort_unless($current->environments()->count() === 1
                && $environment->id === $snapshot->id && $environment->status_revision === $snapshot->status_revision
                && $environment->worker_connection_id === $snapshot->worker_connection_id && $environment->pending_url === null, 409);
            $environment->update(['worker_action_pending' => $fence, 'status_revision' => $environment->status_revision + 1]);
        });
        try {
            $revision = app(EnvironmentDeletionCleanup::class)->prepareWorkerDeletion($snapshot->id, $fence);
            $worker->deleteSite($site->slug, $data['confirmation']);
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['worker' => $exception->getMessage()]);
        }

        DB::transaction(function () use ($site, $snapshot, $revision): void {
            $current = Site::lockForUpdate()->findOrFail($site->id);
            $environment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless($current->environments()->count() === 1 && $environment->id === $snapshot->id
                && $environment->worker_deletion_pending && $environment->status_revision === $revision
                && $environment->worker_connection_id === $snapshot->worker_connection_id, 409);
            $environment->deleteOrFail();
            $current->deleteOrFail();
        });

        if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
            return response()->json(['deleted' => true]);
        }

        return $this->sitesRedirect()->with('status', Copy::text('messages.sites.management.site-and-development-data-permanently-deleted'));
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
            $environment = $site->rootEnvironment;
            abort_unless($site->organization_id === null && $environment
                && ! $environment->worker_claim_confirmed, 404);
            abort_unless($site->environments()->count() === 1, 409);
            if (CloudflareRoute::where('site_environment_id', $environment->id)->exists()) {
                throw ValidationException::withMessages(['site' => Copy::text('messages.sites.management.remove-managed-cloudflare-routes-before-releasing-this')]);
            }
            $environment->delete();
            if (! $site->environments()->exists()) {
                $site->delete();
            }
        });

        return $this->sitesRedirect()->with('status', Copy::text('messages.sites.management.reservation-released-no-worker-data-was-changed'));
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
