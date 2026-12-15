<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\SiteRecoveries;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CustomerPlanEnvironments
{
    /**
     * Clone each approved request's remaining plan environments from its initial environment.
     *
     * @return void
     */
    public function runPending(): void
    {
        PortalSiteRequest::whereNotNull('site_id')->whereNull('plan_environments_completed_at')
            ->whereDoesntHave('purchase')
            ->where(fn ($query) => $query->whereNull('plan_environments_retry_at')->orWhere('plan_environments_retry_at', '<=', now()))
            ->orderBy('id')->chunkById(50, function ($requests): void {
                foreach ($requests as $request) {
                    $this->advance($request);
                }
            });
    }

    /**
     * Queue at most one clone for a request, or record that every plan environment exists.
     *
     * @param  PortalSiteRequest  $request  Approved, provisioned site request.
     * @return void
     */
    public function advance(PortalSiteRequest $request): void
    {
        $site = Site::with('environments', 'rootEnvironment')->find($request->site_id);
        if ($site === null) {
            $request->update(['plan_environments_completed_at' => now()]);

            return;
        }
        $missing = $this->missing($request, $site);
        if ($missing === []) {
            $request->update(['plan_environments_completed_at' => now(), 'plan_environments_retry_at' => null]);

            return;
        }
        $root = $site->rootEnvironment;
        if ($root === null || $root->status !== 'ready' || ! $root->worker_claim_confirmed || $root->worker_action_pending
            || $root->worker_deletion_pending || $site->emergency_stop_requested_at !== null
            || $request->billing_stopped_at !== null || $request->subscription?->cancellation_requested_at !== null
            || SiteRecovery::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()
            || SiteSyncRun::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown'])->exists()) {
            return;
        }
        try {
            app(SiteRecoveries::class)->clone($site, $root->name, $missing[0]);
            $request->update(['plan_environments_retry_at' => null]);
        } catch (RuntimeException|ValidationException|HttpExceptionInterface $exception) {
            report($exception);
            $request->update(['plan_environments_retry_at' => now()->addMinutes(10)]);
        }
    }

    /**
     * List plan environments the site does not have yet, in creation order.
     *
     * @param  PortalSiteRequest  $request  Approved request terms.
     * @param  Site  $site  Provisioned site.
     * @return array<int, string> Missing environment types.
     */
    private function missing(PortalSiteRequest $request, Site $site): array
    {
        $planned = array_keys($request->plan_snapshot['environments'] ?? []);
        $existing = $site->environments->pluck('name')->all();

        return array_values(array_filter(['development', 'staging', 'production'],
            fn (string $name): bool => in_array($name, $planned, true) && ! in_array($name, $existing, true) && $site->allowsEnvironment($name)));
    }
}
