<?php

namespace MM\Aeris\Sites\Controllers;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\RuntimeUpgrades;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Services\WorkerReleases;
use RuntimeException;

class RuntimeUpgradeController extends Controller
{
    /**
     * Show the reviewed release and the latest operation for one environment.
     *
     * @param  Request  $request  Authorized scoped request.
     * @param  WorkerReleases  $releases  Published release discovery.
     * @return View|RedirectResponse Runtime review or active site activity.
     */
    public function show(Request $request, WorkerReleases $releases): View|RedirectResponse
    {
        $environment = $this->environment($request);
        $candidate = $request->session()->get('environment_runtime_candidate');
        if (! is_array($candidate) || ($candidate['environment_id'] ?? null) !== $environment->id
            || ($candidate['worker_id'] ?? null) !== $environment->worker_connection_id) {
            $candidate = null;
        }

        $runs = RuntimeUpgradeRun::where('site_environment_id', $environment->id);
        $fence = $environment->worker_action_pending;
        $run = is_string($fence) && str_starts_with($fence, 'runtime:')
            ? (clone $runs)->whereKey(substr($fence, 8))->first()
            : $runs->latest()->first();
        if ($run && $fence === 'runtime:'.$run->id) {
            return $this->site($request, $environment);
        }

        return view('aeris::environments.runtime', [
            'environment' => $environment, 'site' => $environment->site,
            'candidate' => $candidate, 'discovery' => $releases->tags(),
            'run' => $run,
            'routePrefix' => $this->prefix($request), 'parameters' => $this->parameters($request, $environment),
        ]);
    }

    /**
     * Resolve a published release and record the exact environment reviewed.
     *
     * @param  Request  $request  Selected published version.
     * @param  WorkerReleases  $releases  Release discovery.
     * @return RedirectResponse Reviewed release or visible failure.
     */
    public function resolve(Request $request, WorkerReleases $releases): RedirectResponse
    {
        $environment = $this->environment($request);
        $data = $request->validate(['version' => ['required', 'string', 'max:128', Rule::in($releases->tags()['tags'])]]);
        $request->session()->forget('environment_runtime_candidate');
        app(SiteEnvironmentOperations::class)->assertIdle($environment);
        abort_unless($environment->status === 'ready', 409);
        try {
            $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($environment);
            if (! $worker->identity()['runtime_upgrade_supported']) {
                throw new RuntimeException(Copy::text('pages.environment-runtime.unsupported'));
            }
            $source = $worker->getSite($environment->worker_site_slug);
            $candidate = $worker->resolveRuntimeRelease($data['version']);
            $request->session()->put('environment_runtime_candidate', [
                'environment_id' => $environment->id, 'worker_id' => $environment->worker_connection_id,
                'source' => $source, 'release' => $candidate,
            ]);
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->back($request, $environment)->withErrors(['runtime' => Copy::text('pages.environment-runtime.resolve-failed')]);
        }

        return $this->back($request, $environment);
    }

    /**
     * Persist approval before sending the worker migration request.
     *
     * @param  Request  $request  Explicit confirmation of the reviewed release.
     * @param  RuntimeUpgrades  $upgrades  Durable coordinator.
     * @return RedirectResponse The operation status.
     */
    public function start(Request $request, RuntimeUpgrades $upgrades): RedirectResponse
    {
        $environment = $this->environment($request);
        $data = $request->validate(['confirmation' => ['required', 'string', Rule::in([$environment->worker_site_slug])],
            'confirmed' => ['accepted'], 'version' => ['required', 'string'], 'reference' => ['required', 'string']]);
        $candidate = $request->session()->get('environment_runtime_candidate');
        abort_unless(is_array($candidate) && ($candidate['environment_id'] ?? null) === $environment->id
            && ($candidate['worker_id'] ?? null) === $environment->worker_connection_id
            && ($candidate['release']['reference'] ?? null) === $data['reference']
            && ($candidate['release']['manifest']['version'] ?? null) === $data['version']
            && is_array($candidate['source'] ?? null), 409);
        $authorize = $this->authorize($request, $environment->site->organization_id);
        $run = $upgrades->reserve($environment, $candidate['release'], $candidate['source'], $environment->site->organization_id, $authorize);
        $request->session()->forget('environment_runtime_candidate');
        $upgrades->queue($run, $request->user('web')->id);

        return $this->site($request, $environment);
    }

    /**
     * Submit a previously reserved operation whose preflight did not run.
     *
     * @param  Request  $request  Authorized operation.
     * @param  RuntimeUpgrades  $upgrades  Durable coordinator.
     * @return RedirectResponse The operation status.
     */
    public function submit(Request $request, RuntimeUpgrades $upgrades): RedirectResponse
    {
        $environment = $this->environment($request);
        $run = $this->run($request, $environment);
        abort_unless($run->state === 'reserved' && $environment->site->emergency_stop_requested_at === null, 409);
        $upgrades->queue($run, $request->user('web')->id);

        return $this->site($request, $environment);
    }

    /**
     * Reconcile the original operation without repeating a data mutation.
     *
     * @param  Request  $request  Authorized operation.
     * @param  RuntimeUpgrades  $upgrades  Durable coordinator.
     * @return RedirectResponse Updated status.
     */
    public function check(Request $request, RuntimeUpgrades $upgrades): RedirectResponse
    {
        $environment = $this->environment($request);
        $upgrades->reconcile($this->run($request, $environment), $this->authorize($request, $environment->site->organization_id));

        return $this->site($request, $environment);
    }

    /**
     * Retry the same approved operation identifier after an unconfirmed response.
     *
     * @param  Request  $request  Authorized operation.
     * @param  RuntimeUpgrades  $upgrades  Durable coordinator.
     * @return RedirectResponse Updated status.
     */
    public function retry(Request $request, RuntimeUpgrades $upgrades): RedirectResponse
    {
        $environment = $this->environment($request);
        $run = $upgrades->retry($this->run($request, $environment), $this->authorize($request, $environment->site->organization_id));
        if (in_array($run->state, ['submitted', 'queued', 'running', 'unknown'], true)) {
            $upgrades->queue($run, $request->user('web')->id);
        }

        return $this->site($request, $environment);
    }

    /**
     * Approve recovery from the upgrade's verified safety backup.
     *
     * @param  Request  $request  Explicit recovery confirmation.
     * @param  RuntimeUpgrades  $upgrades  Durable coordinator.
     * @return RedirectResponse Recovery status.
     */
    public function recover(Request $request, RuntimeUpgrades $upgrades): RedirectResponse
    {
        $environment = $this->environment($request);
        $request->validate(['confirmation' => ['required', 'string', Rule::in([$environment->worker_site_slug])], 'confirmed' => ['accepted']]);
        $run = $upgrades->recover($this->run($request, $environment), $this->authorize($request, $environment->site->organization_id));
        if (in_array($run->state, ['submitted', 'queued', 'running', 'unknown'], true)) {
            $upgrades->queue($run, $request->user('web')->id);
        }

        return $this->site($request, $environment);
    }

    /**
     * Cancel an approval that was never submitted.
     *
     * @param  Request  $request  Authorized operation.
     * @param  RuntimeUpgrades  $upgrades  Durable coordinator.
     * @return RedirectResponse Cancelled status.
     */
    public function cancel(Request $request, RuntimeUpgrades $upgrades): RedirectResponse
    {
        $environment = $this->environment($request);
        $upgrades->cancel($this->run($request, $environment), $this->authorize($request, $environment->site->organization_id));

        return $this->site($request, $environment);
    }

    /**
     * Constrain the environment to the route's organization and site.
     *
     * @param  Request  $request  Scoped route.
     * @return SiteEnvironment Authorized environment.
     */
    private function environment(Request $request): SiteEnvironment
    {
        $site = Site::findOrFail($request->route('site'));
        $organization = $request->route('organization');
        abort_unless($site->organization_id === ($organization === null ? null : (int) $organization), 404);

        return $site->environments()->findOrFail($request->route('environment'));
    }

    /**
     * Resolve an operation only within its environment.
     *
     * @param  Request  $request  Scoped route.
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @return RuntimeUpgradeRun Scoped operation.
     */
    private function run(Request $request, SiteEnvironment $environment): RuntimeUpgradeRun
    {
        return RuntimeUpgradeRun::where('site_id', $environment->site_id)
            ->where('site_environment_id', $environment->id)->findOrFail($request->route('run'));
    }

    /**
     * Recheck the actor and organization assignment inside each durable transaction.
     *
     * @param  Request  $request  Authenticated browser request.
     * @param  int|null  $organizationId  Expected owner.
     * @return Closure Authorization check.
     */
    private function authorize(Request $request, ?int $organizationId): Closure
    {
        return app(RuntimeUpgrades::class)->authorizeActor($request->user('web')->id, $organizationId);
    }

    /**
     * Build the route prefix for the current ownership scope.
     *
     * @param  Request  $request  Scoped route.
     * @return string Environment route prefix.
     */
    private function prefix(Request $request): string
    {
        return $request->route('organization') === null ? 'sites.environments' : 'organizations.sites.environments';
    }

    /**
     * Build the scoped environment route parameters.
     *
     * @param  Request  $request  Scoped route.
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @return array<string, int> Route parameters.
     */
    private function parameters(Request $request, SiteEnvironment $environment): array
    {
        $parameters = ['site' => $environment->site_id, 'environment' => $environment->id];
        if ($request->route('organization') !== null) {
            $parameters = ['organization' => (int) $request->route('organization')] + $parameters;
        }

        return $parameters;
    }

    /**
     * Return to the scoped runtime page.
     *
     * @param  Request  $request  Scoped route.
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @return RedirectResponse Runtime page redirect.
     */
    private function back(Request $request, SiteEnvironment $environment): RedirectResponse
    {
        return redirect()->route($this->prefix($request).'.runtime.show', $this->parameters($request, $environment));
    }

    /**
     * Return runtime activity to the shared site task display.
     *
     * @param  Request  $request  Scoped route.
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @return RedirectResponse Site activity redirect.
     */
    private function site(Request $request, SiteEnvironment $environment): RedirectResponse
    {
        return redirect()->route(str_replace('.environments', '', $this->prefix($request)).'.show',
            collect($this->parameters($request, $environment))->except('environment')->all());
    }
}
