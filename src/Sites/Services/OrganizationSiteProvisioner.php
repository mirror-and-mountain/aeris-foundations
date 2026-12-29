<?php

namespace MM\Aeris\Sites\Services;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\Features\Features;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareHostnameConflict;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareSettingsLock;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerSetup;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareZones;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Jobs\ReplenishWorkerPool;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class OrganizationSiteProvisioner
{
    /**
     * Reserve and provision an organization site behind its worker's Cloudflare tunnel without retaining credentials.
     *
     * @param  Organization  $organization  Authorized organization.
     * @param  array<string, mixed>  $data  Validated site details, with administrator details for applications that need one.
     * @param  array<string, array<string, mixed>>  $plan  Approved environment allocations.
     * @param  array<string, mixed>  $size  Approved initial size snapshot.
     * @param  array<string, mixed>  $extensions  Validated form extensions.
     * @param  Closure|null  $reserved  Optional transaction callback receiving the reserved site.
     * @param  string|null  $resourceHoldId  Authoritative worker reservation for a paid order.
     * @return Site Confirmed site.
     */
    public function create(Organization $organization, #[\SensitiveParameter] array $data, array $plan, array $size, array $extensions = [], ?Closure $reserved = null, ?string $resourceHoldId = null): Site
    {
        if (! app(Features::class)->enabled('aeris.web-hosting')) {
            throw ValidationException::withMessages(['site' => Copy::text('pages.services.web-hosting.portal-required')]);
        }
        if (! app(ApplicationRegistry::class)->has($data['application'] ?? null)) {
            throw ValidationException::withMessages(['application' => Copy::text('messages.plans.application-unavailable')]);
        }
        app(SiteBackupLocation::class)->fromInput($data);
        $workerId = (int) $data['worker_connection_id'];
        $environmentName = $data['environment'];
        if (! ResourcePlans::valid($plan) || ! isset($plan[$environmentName])) {
            throw ValidationException::withMessages(['resources' => Copy::text('messages.sites.environments.plan.initial-not-included')]);
        }
        abort_unless($organization->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
        if (Site::where('slug', $data['slug'])->exists() || PortalPurchase::where('reserved_slug', $data['slug'])
            ->when($resourceHoldId !== null, fn ($query) => $query->where('hold_id', '!=', $resourceHoldId))->exists()) {
            throw ValidationException::withMessages(['site' => Copy::text('messages.users.site-creation.the-site-slug-or-domain-is-already')]);
        }
        $zones = app(CloudflareZones::class);
        $requestedZone = $data['cloudflare_zone_id'] ?? null;
        $zoneId = $resourceHoldId !== null && $requestedZone !== null ? $requestedZone : $zones->select($requestedZone);
        $allocation = $plan[$environmentName];
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($workerId));
        $workerSizeId = null;
        if ($resourceHoldId === null) {
            $status = ResourcePlans::status($worker);
            ResourcePlans::assertEnvironmentSlots($status, [$environmentName]);
            ResourcePlans::assertCapacity(ResourcePlans::placementCapacity($status, 1), $plan, states: [$environmentName => 'provisioning']);
            ResourcePlans::assertHostingSizeCapacity($status, $environmentName, $size['id'] ?? null, $allocation);
            if (($status['hosting_size_policy_supported'] ?? false) === true) {
                $workerSizeId = $size['id'] ?? null;
            }
        } else {
            $hold = $worker->resourceHold($resourceHoldId);
            if ($hold['root_slug'] !== $data['slug']
                || ($hold['environments'][$environmentName]['slug'] ?? null) !== $data['slug']
                || ($hold['environments'][$environmentName]['resources'] ?? null) != $allocation) {
                throw ValidationException::withMessages(['resources' => 'The held worker reservation does not match this site.']);
            }
            $workerSizeId = $hold['environments'][$environmentName]['size_id'] ?? null;
            if ($workerSizeId !== null && $workerSizeId !== ($size['id'] ?? null)) {
                throw ValidationException::withMessages(['resources' => 'The held worker reservation does not match this hosting size.']);
            }
        }
        $routing = app(CloudflareRouting::class);
        try {
            $publicUrl = $routing->siteUrl($data['slug'], $environmentName, $workerId, $zoneId);
            if ($publicUrl === null && app(CloudflareApi::class)->automaticDomains()) {
                $routing->automaticSiteUrl($data['slug'], $environmentName, $zoneId);
                app(CloudflareWorkerSetup::class)->prepare(WorkerConnection::findOrFail($workerId));
                $publicUrl = $routing->siteUrl($data['slug'], $environmentName, $workerId, $zoneId);
            }
            if ($publicUrl === null) {
                throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.users.site-creation.cloudflare-required')]);
            }
            $routing->ensureWorkerTunnel($workerId);
        } catch (RuntimeException $exception) {
            report($exception);
            throw ValidationException::withMessages(['domain_id' => $exception->getMessage()]);
        }
        try {
            [$connection, $site] = app(CloudflareSettingsLock::class)->transaction(function () use ($organization, $data, $workerId, $environmentName, $routing, $publicUrl, $plan, $allocation, $size, $extensions, $reserved, $resourceHoldId, $zones, $requestedZone, $zoneId): array {
                $backupLocation = app(SiteBackupLocation::class)->forPersistence($data);
                $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
                if (($resourceHoldId === null && $zones->select($requestedZone) !== $zoneId)
                    || $routing->siteUrl($data['slug'], $environmentName, $workerId, $zoneId) !== $publicUrl) {
                    throw ValidationException::withMessages(['worker_connection_id' => Copy::text('pages.workers.routing.errors.policy-changed')]);
                }
                $org = Models::organization()::query()->lockForUpdate()->findOrFail($organization->id);
                abort_unless($org->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                $site = new Site(['slug' => $data['slug'], 'application' => $data['application'], 'title' => $data['title'], 'resource_plan' => $plan,
                    'backup_location' => $backupLocation, 'cloudflare_zone_id' => $zoneId]);
                $org->sites()->save($site);
                if ($extensions !== []) {
                    app(FormFields::class)->save($site, $extensions);
                }
                $environment = $site->environments()->create([
                    'name' => $environmentName, 'worker_site_slug' => $data['slug'], 'worker_connection_id' => $workerId,
                    'status' => 'provisioning', 'worker_claim_confirmed' => false, 'pending_url' => $publicUrl,
                    'resource_allocation' => $allocation, 'size_snapshot' => ['id' => $size['id'] ?? null, 'name' => $size['name'], 'allocation' => $allocation],
                ]);
                app(EnvironmentUptime::class)->setEnabled($environment, (bool) ($data['uptime_enabled'] ?? false));
                app(SiteEnvironmentOperations::class)->reserveAddress($environment, $publicUrl);
                if ($reserved !== null) {
                    $reserved($site);
                }
                if ($resourceHoldId === null) {
                    ReplenishWorkerPool::afterClaim($connection->worker_pool_id);
                }

                return [$connection, $site];
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! Site::where('slug', $data['slug'])->exists()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['site' => Copy::text('messages.users.site-creation.the-site-slug-or-domain-is-already')]);
        }
        try {
            $payload = ['slug' => $data['slug'], 'application' => $data['application'], 'title' => $data['title'], 'port' => 0, 'auto_port' => true,
                'environment' => $environmentName, 'resources' => $allocation,
                'public_url' => $publicUrl, 'managed_ingress' => true];
            if (app(ApplicationRegistry::class)->requiresAdministrator($data['application'])) {
                $payload += ['admin_user' => $data['admin_user'], 'admin_email' => $data['admin_email'], 'admin_password' => $data['password']];
            }
            if ($resourceHoldId !== null) {
                $payload['resource_hold_id'] = $resourceHoldId;
            }
            if ($workerSizeId !== null) {
                $payload['size_id'] = $workerSizeId;
            }
            $result = AerisWorker::forConnection($connection)->createSite($payload);
            if ($environmentName !== 'development' && ($result['environment'] ?? null) !== $environmentName) {
                throw new RuntimeException(Copy::text('messages.users.site-creation.the-worker-did-not-confirm-the-requested'));
            }
        } catch (RuntimeException $exception) {
            DB::transaction(function () use ($site): void {
                $site->rootEnvironment()->where('worker_claim_confirmed', false)->lockForUpdate()->first()?->update([
                    'status' => 'failed', 'error' => Copy::text('messages.users.site-creation.the-request-failed-or-its-outcome-is-unknown-do-not-retry-until-the-outcome-is-known'),
                ]);
            });
            throw new SiteProvisioningFailed($site, false, Copy::text('messages.users.site-creation.the-request-failed-or-its-outcome-is-unknown-the-reservation-was-retained-do-not-retry-until-the-outcome-is-known'), $exception);
        }
        DB::transaction(function () use ($organization, $site, $result): void {
            $locked = Models::organization()::query()->lockForUpdate()->findOrFail($organization->id);
            $current = $locked->sites()->lockForUpdate()->findOrFail($site->id);
            $environment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless(! $environment->worker_claim_confirmed && $environment->worker_site_slug === $result['slug'], 409);
            $environment->update(['port' => $result['port'], 'url' => $result['url'], 'status' => $result['status'],
                'error' => $result['error'], 'worker_claim_confirmed' => true, 'pending_url' => null]);
        });
        try {
            $routing->publishSite($site->rootEnvironment()->firstOrFail());
        } catch (RuntimeException $exception) {
            report($exception);
            $message = ($exception instanceof CloudflareHostnameConflict ? $exception->getMessage().' ' : '')
                .Copy::text('messages.shared.runtime.site-route-unconfirmed');
            throw new SiteProvisioningFailed($site, true, $message, $exception);
        }

        return $site->fresh();
    }
}
