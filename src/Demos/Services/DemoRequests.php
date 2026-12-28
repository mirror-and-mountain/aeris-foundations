<?php

namespace MM\Aeris\Demos\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Demos\Jobs\RunDemoProvision;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use Throwable;

class DemoRequests
{
    /**
     * Reserve a token-owned clone and source snapshot before any restore submission.
     *
     * @param  ApiToken  $token  Portal-wide demo writer.
     * @param  string  $key  Client-supplied retry identity.
     * @param  Closure|null  $authorize  Recheck browser access under reservation locks.
     * @return DemoRequest Durable request, including an existing request for the same key.
     */
    public function reserve(ApiToken $token, string $key, ?Closure $authorize = null): DemoRequest
    {
        if (! preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $key)) {
            throw ValidationException::withMessages(['idempotency_key' => 'Provide an idempotency key of up to 128 letters, digits, periods, underscores, colons or hyphens.']);
        }
        $hash = hash('sha256', $key);
        $owner = ApiToken::findOrFail($token->id);
        abort_unless($owner->organization_id === null && $owner->allows('demos:write'), 403);
        $existing = DemoRequest::where('api_token_id', $owner->id)->where('idempotency_hash', $hash)->first();
        if ($existing !== null) {
            return $existing;
        }
        $settings = PortalSetting::current();
        abort_unless($settings->demo_site_enabled, 404);
        app(DemoFeature::class)->assertCloudflareReady();
        $source = Site::query()->find($settings->demo_source_site_id);
        $environment = $source?->rootEnvironment;
        if ($source === null || $source->organization_id === null || $environment === null
            || $environment->name !== 'development' || $environment->worker_connection_id === null
            || $environment->worker_site_slug !== $source->slug || ! $environment->worker_claim_confirmed
            || $environment->status !== 'ready'
            || ! ResourceAllocations::valid($environment->resource_allocation, 'development')) {
            throw ValidationException::withMessages(['demo' => 'Provision and verify the demo source before requesting a clone.']);
        }
        $workerId = $environment->worker_connection_id;
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($workerId));
        $worker->checkDemoRestoreSupport();
        $plan = ResourcePlans::fromAllocation($environment->resource_allocation, 'development');
        $status = ResourcePlans::status($worker);
        $snapshot = $environment->size_snapshot;
        $sizeId = is_array($snapshot) && ($snapshot['allocation'] ?? null) == $environment->resource_allocation
            && is_string($snapshot['id'] ?? null) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $snapshot['id'])
            ? $snapshot['id'] : null;
        ResourcePlans::assertEnvironmentSlots($status, ['development']);
        ResourcePlans::assertCapacity(ResourcePlans::placementCapacity($status, 1), $plan, states: ['development' => 'provisioning']);
        ResourcePlans::assertHostingSizeCapacity($status, 'development', $sizeId, $environment->resource_allocation);
        $workerSizeId = ($status['hosting_size_policy_supported'] ?? false) === true ? $sizeId : null;
        if ($workerSizeId !== null) {
            $observed = $worker->getSite($environment->worker_site_slug);
            if (($observed['environment'] ?? null) !== 'development' || ($observed['status'] ?? null) !== 'ready'
                || ($observed['resources'] ?? null) != $environment->resource_allocation
                || (isset($observed['size_id']) && $observed['size_id'] !== $workerSizeId)) {
                throw ValidationException::withMessages(['demo' => 'The demo source hosting size or resources differ from the worker. Reconcile the source before requesting a clone.']);
            }
        }
        $slug = 'demo-'.bin2hex(random_bytes(12));
        $routing = app(CloudflareRouting::class);
        $url = $routing->siteUrl($slug, 'development', $workerId);
        if ($url === null) {
            throw ValidationException::withMessages(['demo' => 'The demo worker must have Cloudflare routing enabled.']);
        }

        return DB::transaction(function () use ($token, $hash, $source, $environment, $workerId, $workerSizeId, $plan, $slug, $url, $routing, $authorize): DemoRequest {
            $authorize?->__invoke();
            $owner = ApiToken::query()->lockForUpdate()->findOrFail($token->id);
            abort_unless($owner->organization_id === null && $owner->allows('demos:write'), 403);
            $existing = DemoRequest::where('api_token_id', $owner->id)->where('idempotency_hash', $hash)->first();
            if ($existing !== null) {
                return $existing;
            }
            $currentSource = Site::query()->lockForUpdate()->findOrFail($source->id);
            abort_unless($currentSource->organization_id === $source->organization_id && $currentSource->slug === $source->slug, 409);
            $settings = PortalSetting::query()->lockForUpdate()->findOrFail(1);
            abort_unless($settings->demo_site_enabled && $settings->demo_source_site_id === $source->id, 409);
            $tables = $settings->demo_reset_tables ?? [];
            if (! is_array($tables) || ! array_is_list($tables) || count($tables) > 500
                || ! is_int($settings->demo_lifetime_seconds) || $settings->demo_lifetime_seconds < 1
                || $settings->demo_lifetime_seconds > 9223372036) {
                throw ValidationException::withMessages(['demo' => 'The saved demo settings are invalid.']);
            }
            $seen = [];
            foreach ($tables as $table) {
                if (! is_string($table) || ! preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $table) || isset($seen[$table])) {
                    throw ValidationException::withMessages(['demo' => 'The saved demo settings are invalid.']);
                }
                $seen[$table] = true;
            }
            $current = SiteEnvironment::query()->lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->site_id === $source->id && $current->worker_connection_id === $workerId
                && $current->name === 'development' && $current->worker_site_slug === $environment->worker_site_slug
                && $current->status === 'ready' && $current->worker_claim_confirmed
                && $current->resource_allocation === $environment->resource_allocation
                && $current->size_snapshot === $environment->size_snapshot, 409);
            abort_unless($routing->siteUrl($slug, 'development', $workerId) === $url, 409);
            $backup = app(SiteBackups::class)->queue($current);
            $backup->update(['provenance' => 'demo']);
            $site = $currentSource->organization->sites()->create(['slug' => $slug, 'application' => $currentSource->application, 'title' => 'Demo', 'resource_plan' => $plan]);
            $demo = new DemoRequest([
                'api_token_id' => $owner->id, 'idempotency_hash' => $hash, 'source_site_id' => $source->id,
                'source_environment_id' => $current->id, 'site_id' => $site->id, 'worker_connection_id' => $workerId,
                'backup_id' => $backup->id, 'restore_id' => (string) Str::uuid(), 'slug' => $slug,
                'source_slug' => $source->slug, 'url' => $url, 'resources' => $current->resource_allocation, 'worker_size_id' => $workerSizeId,
                'reset_tables' => $tables, 'lifetime_seconds' => $settings->demo_lifetime_seconds,
                'provision_by' => now()->addHours(4), 'state' => 'queued', 'phase' => 'backup',
            ]);
            $demo->saveOrFail();
            $destination = $site->environments()->create([
                'name' => 'development', 'worker_site_slug' => $slug, 'worker_connection_id' => $workerId,
                'status' => 'provisioning', 'worker_claim_confirmed' => false, 'pending_url' => $url,
                'worker_action_pending' => 'demo:'.$demo->id, 'resource_allocation' => $current->resource_allocation,
                'size_snapshot' => $current->size_snapshot,
            ]);
            app(SiteEnvironmentOperations::class)->reserveAddress($destination, $url);
            app(DemoCredentials::class)->reserve($demo->id, $owner, [
                'username' => 'demo_admin', 'password' => bin2hex(random_bytes(24)), 'url' => $url,
            ], $demo->provision_by);
            DB::afterCommit(function () use ($demo): void {
                try {
                    RunDemoProvision::dispatch($demo->id);
                } catch (Throwable $exception) {
                    report($exception);
                    DemoRequest::whereKey($demo->id)->where('state', 'queued')
                        ->update(['state' => 'unknown', 'error' => 'Demo provisioning could not be queued; the reservation remains fenced.']);
                }
            });

            return $demo;
        });
    }
}
