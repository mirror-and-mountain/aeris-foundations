<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareTunnel;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;

class CloudflareCleanup
{
    /**
     * Reuse the owned-resource deletion services and their uncertainty safeguards.
     *
     * @param  CloudflareRouting  $routing  Managed routes, connectors and tunnels.
     * @param  CloudflareHostnameManager  $hostnames  Organization custom hostnames.
     * @param  CloudflareTunnelManager  $tunnels  Legacy recorded worker tunnels.
     * @return void
     */
    public function __construct(
        private CloudflareRouting $routing,
        private CloudflareHostnameManager $hostnames,
        private CloudflareTunnelManager $tunnels,
    ) {}

    /**
     * Remove unused owned routing, retaining credentials and reservations on failure.
     *
     * @param  Integration  $integration  The connected account under the settings lock.
     * @return void
     */
    public function run(Integration $integration): void
    {
        DB::transaction(function () use ($integration): void {
            $current = Integration::lockForUpdate()->findOrFail($integration->id);
            WorkerConnection::lockForUpdate()->get();
            SiteEnvironment::lockForUpdate()->get();
            $this->assertSafe($current);
            $current->forceFill(['settings' => array_replace($current->settings ?? [], ['cleanup_pending' => true])])->saveOrFail();
            WorkerConnection::where('cloudflare_enabled', true)->update(['cloudflare_enabled' => false]);
        });

        foreach (CloudflareHostname::with('domain')->orderBy('id')->get() as $hostname) {
            $this->assertSafe($integration->fresh());
            Cache::lock('organization-domain:'.$hostname->organization_domain_id, 240)->block(5, function () use ($hostname): void {
                $this->hostnames->delete($hostname->domain->organization_id, $hostname->domain->id, $hostname->domain->hostname);
            });
        }
        foreach (CloudflareRoute::orderBy('id')->get() as $route) {
            $this->assertSafe($integration->fresh());
            $this->routing->remove($route, $route->hostname);
        }
        foreach (CloudflareDeployment::orderBy('id')->get() as $deployment) {
            $this->assertSafe($integration->fresh());
            if ($deployment->state !== 'deleting' || ! $this->routing->recoverDeletion($deployment)) {
                $this->routing->delete($deployment->fresh(), $deployment->name);
            }
            WorkerConnection::whereKey($deployment->worker_connection_id)->update([
                'cloudflare_checked_at' => null, 'cloudflare_connector_status' => null,
            ]);
        }
        foreach (CloudflareTunnel::orderBy('id')->get() as $tunnel) {
            $this->assertSafe($integration->fresh());
            $this->tunnels->delete($tunnel->worker_connection_id, $tunnel->name);
        }
        $this->assertSafe($integration->fresh());
    }

    /**
     * Protect restore access before any cleanup or credential reset.
     *
     * @return void
     */
    public function assertNoBackupDependencies(): void
    {
        if (app(CloudflareR2Storage::class)->hasSiteDependencies()) {
            throw ValidationException::withMessages(['connection' => Copy::text('messages.integrations.management.r2-sites-need-credentials')]);
        }
        $backups = SiteBackup::where('storage_disk', 'like', 'aeris-r2:%')->pluck('storage_disk');
        if ($backups->contains(fn (string $disk): bool => preg_match('/\Aaeris-r2:[0-9a-f]{64}\z/', $disk) === 1)) {
            throw ValidationException::withMessages(['connection' => Copy::text('messages.integrations.management.r2-backups-still-need-the-saved-credentials')]);
        }
    }

    /**
     * Refuse active dependencies and unresolved operations before deleting anything else.
     *
     * @param  Integration  $integration  Account configuration retained during cleanup.
     * @return void
     */
    private function assertSafe(Integration $integration): void
    {
        $this->assertNoBackupDependencies();
        $routes = CloudflareRoute::all();
        $hostnames = CloudflareHostname::with('domain')->get();
        $deployments = CloudflareDeployment::all();
        $tunnels = CloudflareTunnel::all();
        $workers = $deployments->pluck('worker_connection_id')->merge($tunnels->pluck('worker_connection_id'))
            ->merge(WorkerConnection::where('cloudflare_enabled', true)->pluck('id'))->filter()->unique();
        $hosts = $routes->pluck('hostname')->merge($hostnames->map(fn ($hostname) => $hostname->domain?->hostname))->filter()
            ->map(fn (string $host): string => strtolower($host));
        $bases = collect([$integration->settings['base_domain'] ?? null, $integration->settings['zone_name'] ?? null])
            ->merge(array_column($integration->settings['hosting_zones'] ?? [], 'name'))
            ->filter(fn ($base): bool => is_string($base) && $base !== '')->map(fn (string $base): string => strtolower(rtrim($base, '.')));
        $inUse = SiteEnvironment::where('status', '!=', 'removed')->get()->contains(function (SiteEnvironment $environment) use ($workers, $hosts, $bases): bool {
            if ($workers->contains($environment->worker_connection_id)
                && ($environment->worker_action_pending !== null || $environment->worker_deletion_pending || ! $environment->worker_claim_confirmed
                    || str_starts_with($environment->url ?? '', 'https://') || str_starts_with($environment->pending_url ?? '', 'https://'))) {
                return true;
            }
            foreach ([$environment->url, $environment->pending_url] as $url) {
                $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
                if (is_string($host) && ($hosts->contains(strtolower($host))
                    || $bases->contains(fn (string $base): bool => strtolower($host) === $base || str_ends_with(strtolower($host), '.'.$base)))) {
                    return true;
                }
            }

            return false;
        });
        if ($inUse || CloudflareSSHHostname::exists()
            || $routes->contains(fn ($route): bool => $route->kind === 'portal' && $route->hostname === parse_url(config('app.url'), PHP_URL_HOST))
            || SiteRecovery::whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()) {
            throw ValidationException::withMessages(['connection' => Copy::text('pages.integrations.cloudflare.cleanup-in-use')]);
        }
        // Deletions this cleanup started are resumed by run(); any other unfinished operation needs Check and fix first.
        if ($deployments->contains(fn ($deployment): bool => ! in_array($deployment->state, ['configured', 'running', 'deleting'], true)
            || $deployment->tunnel_id === null || $deployment->worker_connection_id === null)
            || $routes->contains(fn ($route): bool => $route->kind === 'custom'
                ? $route->state !== 'configured' || ! $hostnames->contains('site_environment_id', $route->site_environment_id)
                : ! in_array($route->state, ['configured', 'deleting'], true))
            || $hostnames->contains(fn ($hostname): bool => $hostname->state !== 'recorded' || $hostname->remote_id === null || $hostname->domain === null)
            || $tunnels->contains(fn ($tunnel): bool => $tunnel->state !== 'recorded' || $tunnel->remote_id === null)) {
            throw ValidationException::withMessages(['connection' => Copy::text('pages.integrations.cloudflare.cleanup-unresolved')]);
        }
    }
}
