<?php

namespace MM\Aeris\Demos\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Demos\Models\DemoCredential;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class DemoProvisioning
{
    /**
     * Advance a durable request without repeating a password-bearing worker call.
     *
     * @param  DemoRequest  $request  Reserved demo request.
     * @return DemoRequest Current durable state.
     */
    public function advance(DemoRequest $request): DemoRequest
    {
        try {
            return Cache::lock('demo-request:'.$request->id, 1100)->block(5, function () use ($request): DemoRequest {
                $demo = DemoRequest::findOrFail($request->id);
                if (! in_array($demo->state, ['queued', 'running'], true)) {
                    return $demo;
                }
                if (! $demo->provision_by->isFuture()) {
                    $demo->update(['state' => 'failed', 'error' => 'Demo provisioning timed out; cleanup must reconcile its worker reservation.']);

                    return $demo->fresh();
                }
                $backup = SiteBackup::findOrFail($demo->backup_id);
                if ($backup->site_id !== $demo->source_site_id || $backup->site_environment_id !== $demo->source_environment_id
                    || $backup->worker_connection_id !== $demo->worker_connection_id || $backup->worker_site_slug !== $demo->source_slug
                    || $backup->site_slug !== $demo->source_slug || $backup->environment !== 'development') {
                    throw new RuntimeException('The demo source backup no longer matches the reserved source.');
                }
                if (in_array($backup->state, ['failed', 'unknown'], true)) {
                    $demo->update(['state' => 'failed', 'error' => 'The demo source backup did not complete; inspect the backup before cleanup.']);

                    return $demo->fresh();
                }
                if ($backup->state !== 'ready') {
                    return $demo;
                }
                if (! is_int($backup->size) || $backup->size < 1
                    || ! is_string($backup->sha256) || ! preg_match('/\A[a-f0-9]{64}\z/', $backup->sha256)) {
                    throw new RuntimeException('The completed demo source backup has invalid verification metadata.');
                }
                $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($demo->worker_connection_id));
                if ($demo->phase === 'backup') {
                    Cache::lock('site-backup:'.$backup->id, 1100)->block(5, function () use ($worker, $backup, $demo): void {
                        $backup = $backup->fresh();
                        $stream = app(SiteBackups::class)->openVerified($backup);
                        try {
                            $worker->uploadRestore($demo->restore_id, $stream, $backup->size, $backup->sha256);
                        } finally {
                            fclose($stream);
                        }
                    });
                    $demo->update(['state' => 'running', 'phase' => 'uploaded']);

                    return $demo->fresh();
                }
                if ($demo->phase !== 'uploaded') {
                    throw new RuntimeException('The demo provisioning phase is invalid.');
                }
                $credential = DemoCredential::find($demo->id);
                if ($credential === null || $demo->api_token_id === null) {
                    $demo->update(['state' => 'failed', 'error' => 'Demo credentials or their owner are no longer available.']);

                    return $demo->fresh();
                }
                if ($credential->submission_started_at === null) {
                    app(DemoFeature::class)->assertCloudflareReady();
                    app(CloudflareRouting::class)->ensureWorkerTunnel($demo->worker_connection_id);
                    $token = ApiToken::findOrFail($demo->api_token_id);
                    $credentials = app(DemoCredentials::class)->beginSubmission($demo->id, $token);
                    $host = parse_url($demo->url, PHP_URL_HOST);
                    if (! is_string($host) || $host === '') {
                        throw new RuntimeException('The reserved demo hostname is invalid.');
                    }
                    $create = ['application' => Site::whereKey($demo->site_id)->value('application'), 'theme_slug' => $demo->source_slug, 'environment' => 'development', 'title' => 'Demo',
                        'public_url' => $demo->url, 'managed_ingress' => true, 'resources' => $demo->resources];
                    if ($demo->worker_size_id !== null) {
                        $create['size_id'] = $demo->worker_size_id;
                    }
                    $worker->startDemoRestore($demo->slug, $demo->restore_id, $backup->size, $backup->sha256,
                        $create,
                        ['site_slug' => $demo->source_slug, 'environment' => 'development'],
                        ['lifetime_seconds' => $demo->lifetime_seconds, 'reset_tables' => $demo->reset_tables],
                        ['username' => $credentials['username'], 'password' => $credentials['password'], 'email' => 'demo@'.$host]);

                    return $demo->fresh();
                }
                $status = $worker->inspectRestore($demo->slug, $demo->restore_id);
                if ($status === null || in_array($status['state'], ['queued', 'running'], true)) {
                    return $demo;
                }
                if ($status['state'] === 'failed') {
                    $demo->update(['state' => 'failed', 'error' => 'Demo restoration failed; the worker reservation remains fenced for cleanup.']);

                    return $demo->fresh();
                }
                $site = $worker->getSite($demo->slug);
                if (($site['is_demo'] ?? null) !== true || ($site['theme_slug'] ?? null) !== $demo->source_slug
                    || ($site['environment'] ?? null) !== 'development' || ($site['status'] ?? null) !== 'ready'
                    || ($site['url'] ?? null) !== $demo->url || ($site['resources'] ?? null) != $demo->resources
                    || ($demo->worker_size_id !== null && ($site['size_id'] ?? null) !== $demo->worker_size_id)
                    || ! is_string($site['demo_expires_at'] ?? null)) {
                    throw new RuntimeException('The restored worker demo does not match the reserved request.');
                }
                $expiresAt = CarbonImmutable::parse($site['demo_expires_at'])->startOfSecond();
                if (! $expiresAt->isFuture()) {
                    throw new RuntimeException('The restored worker demo has already expired.');
                }
                $environment = DB::transaction(function () use ($demo, $site): SiteEnvironment {
                    $environment = SiteEnvironment::where('site_id', $demo->site_id)->lockForUpdate()->firstOrFail();
                    abort_unless($environment->worker_action_pending === 'demo:'.$demo->id
                        && $environment->worker_connection_id === $demo->worker_connection_id
                        && $environment->worker_site_slug === $demo->slug && ! $environment->worker_deletion_pending, 409);
                    $environment->update(['worker_claim_confirmed' => true, 'port' => $site['port'], 'url' => $site['url'],
                        'pending_url' => null, 'status' => 'ready', 'status_revision' => $environment->status_revision + 1]);

                    return $environment;
                });
                $owner = ApiToken::find($demo->api_token_id);
                if ($owner === null || $owner->organization_id !== null || ! $owner->allows('demos:write')
                    || ! DemoCredential::whereKey($demo->id)->exists()) {
                    $demo->update(['state' => 'failed', 'error' => 'Demo credentials or their owner are no longer available.']);

                    return $demo->fresh();
                }
                app(DemoFeature::class)->assertCloudflareReady();
                app(CloudflareRouting::class)->publishSite($environment);
                $hostname = parse_url($demo->url, PHP_URL_HOST);
                if (! CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'site')
                    ->where('hostname', $hostname)->where('state', 'configured')->exists()) {
                    throw new RuntimeException('The demo Cloudflare route is not confirmed.');
                }
                DB::transaction(function () use ($demo, $expiresAt): void {
                    $owner = ApiToken::query()->lockForUpdate()->find($demo->api_token_id);
                    $current = DemoRequest::lockForUpdate()->findOrFail($demo->id);
                    abort_unless(in_array($current->state, ['queued', 'running'], true) && $current->phase === 'uploaded', 409);
                    if ($owner === null || $owner->organization_id !== null || ! $owner->allows('demos:write')
                        || $current->api_token_id !== $owner->id
                        || ! DemoCredential::whereKey($current->id)->exists()) {
                        $current->update(['state' => 'failed', 'error' => 'Demo credentials or their owner are no longer available.']);

                        return;
                    }
                    app(DemoCredentials::class)->markReady($current->id, $expiresAt);
                    $current->update(['state' => 'ready', 'phase' => 'ready', 'expires_at' => $expiresAt, 'error' => null]);
                });

                return $demo->fresh();
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('The demo request is already being processed.', previous: $exception);
        }
    }
}
