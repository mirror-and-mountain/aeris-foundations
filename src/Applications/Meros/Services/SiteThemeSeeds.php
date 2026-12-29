<?php

namespace MM\Aeris\Applications\Meros\Services;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Applications\Capability;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Sites\Jobs\ReconcileSiteEnvironment;
use MM\Aeris\Sites\Jobs\RunSiteRecovery;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\EnvironmentUptime;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\OperationFailure;
use MM\Aeris\Support\Problems\OperationProblems;
use MM\Aeris\Support\Problems\Problem;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Throwable;

class SiteThemeSeeds
{
    /**
     * Reserve a new remote environment without saving administrator credentials.
     *
     * @param  Site  $site  Authorized source collection.
     * @param  string  $name  Unused destination environment type.
     * @param  int  $workerId  Organization-assigned destination worker.
     * @param  array<string, mixed>  $allocation  Approved portal allocation.
     * @param  string|null  $url  Approved destination address.
     * @param  bool  $automatic  Whether the address uses managed ingress.
     * @param  bool  $uptimeEnabled  Down-detection preference for the new environment.
     * @param  mixed  $sizeId  Selected portal size identifier.
     * @return SiteRecovery Durable seed operation.
     */
    public function reserve(Site $site, string $name, int $workerId, array $allocation, ?string $url, bool $automatic, bool $uptimeEnabled = false, mixed $sizeId = null): SiteRecovery
    {
        $site->requireCapability(Capability::THEME_SEED);
        $queue = config('queue.default');
        if (! in_array(config('queue.connections.'.$queue.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$queue.'.retry_after') <= 1050) {
            throw new RuntimeException(Copy::text('messages.sites.environments.actions.seed-queue-required'));
        }
        abort_unless(in_array($name, ResourcePlans::ENVIRONMENTS, true) && ResourceAllocations::valid($allocation, $name), 422);
        if (! $site->allowsEnvironment($name)) {
            throw ValidationException::withMessages(['name' => Copy::text('messages.sites.environments.plan.not-included')]);
        }
        abort_if($site->customerRequest()->exists(), 409, 'Customer plan environments must remain on the same worker.');
        $site->load('environments', 'rootEnvironment', 'organization');
        $root = $site->rootEnvironment;
        abort_unless($root && $site->organization_id !== null
            && $root->worker_connection_id !== $workerId, 409);
        $localRoot = $site->environments->where('worker_connection_id', $workerId)->sortBy('id')->first();
        abort_unless($site->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists()
            && $site->organization->workerAssignments()->where('worker_connection_id', $root->worker_connection_id)->exists(), 404);
        $operations = app(SiteEnvironmentOperations::class);
        $operations->assertSyncIdle($site);
        $source = $operations->workerForIndividual($root);
        $destination = AerisWorker::forConnection(WorkerConnection::findOrFail($workerId));
        $source->checkThemeSeedSupport();
        $destination->checkThemeSeedSupport(group: $localRoot !== null);
        if ($localRoot !== null) {
            $operations->assertWorkerGroupRoot($site, $localRoot, $destination);
        }
        $size = EnvironmentSizes::assertAvailable($allocation, $name, $sizeId);
        if ($sizeId === null) {
            unset($size['id']);
        }
        $capacity = ResourcePlans::checkEnvironment($destination, $allocation, $name, requireSize: true, sizeId: $size['id'] ?? null);
        $workerSizeId = ($capacity['hosting_size_policy_supported'] ?? false) === true ? ($size['id'] ?? null) : null;

        try {
            return Cache::lock('site-automation:'.$site->id, 240)->block(5, function () use ($site, $root, $localRoot, $name, $workerId, $allocation, $url, $automatic, $operations, $uptimeEnabled, $size, $workerSizeId): SiteRecovery {
                return DB::transaction(function () use ($site, $root, $localRoot, $name, $workerId, $allocation, $url, $automatic, $operations, $uptimeEnabled, $size, $workerSizeId): SiteRecovery {
                    $current = Site::lockForUpdate()->findOrFail($site->id);
                    if (! $current->allowsEnvironment($name)) {
                        throw ValidationException::withMessages(['name' => Copy::text('messages.sites.environments.plan.not-included')]);
                    }
                    $operations->assertSyncIdle($current);
                    WorkerConnection::lockForUpdate()->findOrFail($workerId);
                    $members = $current->environments()->orderBy('id')->lockForUpdate()->get();
                    $source = $members->firstWhere('id', $root->id);
                    abort_unless($source && $source->worker_connection_id === $root->worker_connection_id
                        && $source->worker_site_slug === $root->worker_site_slug && $source->status === 'ready'
                        && $current->organization_id === $site->organization_id
                        && ! $members->contains('name', $name)
                        && $members->where('worker_connection_id', $workerId)->count() === ($localRoot === null ? 0 : 1)
                        && ($localRoot === null || ($members->contains('id', $localRoot->id)
                            && $members->firstWhere('id', $localRoot->id)->worker_site_slug === $localRoot->worker_site_slug
                            && $members->firstWhere('id', $localRoot->id)->status === 'ready'))
                        && $current->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists()
                        && $current->organization->workerAssignments()->where('worker_connection_id', $source->worker_connection_id)->exists(), 409);
                    foreach ($members as $member) {
                        $operations->assertIdle($member);
                        $operations->workerForIndividual($member);
                    }
                    $operations->assertThemeEditingClosed($current);
                    $expectedUrl = app(CloudflareRouting::class)->siteUrl($current->slug, $name, $workerId, $current->cloudflare_zone_id);
                    abort_unless(! $automatic || $expectedUrl === $url, 409);
                    $target = $current->environments()->create([
                        'name' => $name, 'worker_connection_id' => $workerId,
                        'worker_site_slug' => substr($current->slug, 0, 25).'-'.match ($name) {
                            'development' => 'dev', 'staging' => 'stage', 'production' => 'prod'
                        }.'-'.Str::lower(Str::random(6)),
                        'worker_claim_confirmed' => false, 'status' => 'provisioning', 'pending_url' => $url,
                        'resource_allocation' => $allocation,
                        'size_snapshot' => ['id' => $size['id'] ?? null, 'name' => $size['name'], 'allocation' => $allocation],
                    ]);
                    app(EnvironmentUptime::class)->setEnabled($target, $uptimeEnabled);
                    if ($url !== null) {
                        $operations->reserveAddress($target, $url);
                    }
                    $members->push($target);
                    $payload = ['application' => $current->application, 'theme_slug' => $current->slug, 'environment' => $name, 'title' => $current->title,
                        'resources' => $allocation, 'managed_ingress' => $automatic && $url !== null];
                    if ($workerSizeId !== null) {
                        $payload['size_id'] = $workerSizeId;
                    }
                    if ($url !== null) {
                        $payload['public_url'] = $url;
                    }
                    if ($localRoot !== null) {
                        $payload['source_site_slug'] = $localRoot->worker_site_slug;
                    }
                    $entry = ['environment_id' => $target->id, 'name' => $name, 'slug' => $target->worker_site_slug,
                        'worker_id' => $workerId, 'url' => null, 'port' => null, 'source_environment_id' => $source->id,
                        'local_root_environment_id' => $localRoot?->id,
                        'restore_id' => (string) Str::uuid(), 'create' => $payload, 'external_source' => [
                            'site_slug' => $source->worker_site_slug, 'environment' => $source->name,
                            'worker_connection_id' => $source->worker_connection_id,
                        ]];
                    $recovery = SiteRecovery::create(['site_id' => $current->id, 'kind' => 'fresh',
                        'destination_worker_id' => $workerId, 'operation_generation' => 0, 'phase' => 'fencing',
                        'environments' => [$entry], 'routing' => [
                            'organization_id' => $current->organization_id,
                            'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all(),
                            'receipt' => null,
                        ]]);
                    $current->environments()->update(['worker_action_pending' => 'recovery:'.$recovery->id,
                        'status_revision' => DB::raw('status_revision + 1')]);
                    $this->queue($recovery);

                    return $recovery;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.environments.actions.another-site-automation-operation-is-running-please'), previous: $exception);
        }
    }

    /**
     * Stage a source theme under a durable source fence in bounded queue attempts.
     *
     * @param  SiteRecovery  $recovery  Approved seed operation.
     * @return SiteRecovery Current durable progress.
     */
    public function reconcile(SiteRecovery $recovery): SiteRecovery
    {
        try {
            return Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery): SiteRecovery {
                $this->assertActive($recovery);
                $entry = $recovery->environments[0];
                $source = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['external_source']['worker_connection_id']));
                $destination = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['worker_id']));
                $fence = $this->sourceFence($recovery);
                $check = fn () => $this->assertActive($recovery);
                if ($recovery->phase === 'fencing') {
                    $status = $source->distributedSyncFence($entry['external_source']['site_slug'], $fence, 'fence');
                    abort_unless($status['state'] === 'held', 409);
                    $this->advance($recovery, ['state' => 'running', 'phase' => 'exporting']);
                }
                if ($recovery->phase === 'exporting') {
                    $status = $source->distributedSyncProgress($entry['external_source']['site_slug'], $fence, 'seed-export');
                    $check();
                    if ($status['state'] === 'failed') {
                        throw new RuntimeException($status['error'] ?? Copy::text('messages.sites.environments.actions.seed-export-failed'));
                    }
                    abort_if($status['resolved'] || $status['cancel_requested'], 409);
                    if ($status['phase'] !== 'exported') {
                        return $recovery;
                    }
                    $routing = $recovery->routing;
                    $routing['receipt'] = ['size' => $status['size'], 'sha256' => $status['sha256']];
                    $this->advance($recovery, ['phase' => 'transferring', 'routing' => $routing]);
                }
                if ($recovery->phase === 'transferring') {
                    $receipt = $recovery->routing['receipt'];
                    $export = $source->distributedSyncProgress($entry['external_source']['site_slug'], $fence, 'status');
                    $check();
                    abort_unless($export['state'] === 'running' && $export['phase'] === 'exported'
                        && ! $export['resolved'] && ! $export['cancel_requested']
                        && $export['size'] === $receipt['size'] && $export['sha256'] === $receipt['sha256'], 409);
                    app(SiteBackups::class)->transferThemeSeed($source, $destination, $entry['external_source']['site_slug'],
                        $recovery->id, $receipt['size'], $receipt['sha256'], $check);
                    $this->advance($recovery, ['phase' => 'awaiting_credentials']);
                }
                if ($recovery->phase === 'cleanup') {
                    $routing = $recovery->routing;
                    if (! ($routing['source_released'] ?? false)) {
                        $source->distributedSyncFence($entry['external_source']['site_slug'], $fence, 'release');
                        $check();
                        $routing['source_released'] = true;
                        $this->advance($recovery, ['routing' => $routing]);
                    }
                    if (! ($routing['upload_deleted'] ?? false)) {
                        $destination->deleteRestoreUpload($recovery->id);
                        $check();
                        $routing['upload_deleted'] = true;
                        $this->advance($recovery, ['routing' => $routing]);
                    }
                    if (($entry['create']['managed_ingress'] ?? false) && ! ($routing['published'] ?? false)) {
                        $target = SiteEnvironment::findOrFail($entry['environment_id']);
                        app(CloudflareRouting::class)->publishSite($target);
                        $check();
                        $this->assertManagedRoute($target, $entry);
                        $routing['published'] = true;
                        $this->advance($recovery, ['routing' => $routing]);
                    }
                    DB::transaction(function () use ($recovery, $entry): void {
                        $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
                        SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                        $this->assertActive($recovery);
                        $site->environments()->where('worker_action_pending', 'recovery:'.$recovery->id)
                            ->update(['worker_action_pending' => null, 'status_revision' => DB::raw('status_revision + 1')]);
                        $recovery->update(['state' => 'ready', 'phase' => 'complete', 'finished_at' => now(), 'error' => null]);
                        ReconcileSiteEnvironment::dispatch($site->id, $entry['environment_id'])->afterCommit();
                    });
                }

                return $recovery;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.environments.actions.seed-processing'), previous: $exception);
        }
    }

    /**
     * Submit credentials once for a staged theme without persisting or replaying them.
     *
     * @param  SiteRecovery  $recovery  Staged seed operation.
     * @param  string  $user  WordPress administrator username.
     * @param  string  $email  WordPress administrator email.
     * @param  string  $password  WordPress administrator password.
     * @param  Closure|null  $authorize  Recheck browser access while recording creation.
     * @return SiteEnvironment Confirmed provisioning placement.
     */
    public function create(SiteRecovery $recovery, string $user, string $email, #[\SensitiveParameter] string $password, ?Closure $authorize = null): SiteEnvironment
    {
        try {
            return Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery, $user, $email, $password, $authorize): SiteEnvironment {
                $recovery = $recovery->fresh();
                $this->assertActive($recovery);
                abort_unless($recovery->phase === 'awaiting_credentials', 409);
                $entry = $recovery->environments[0];
                $receipt = $recovery->routing['receipt'];
                $source = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['external_source']['worker_connection_id']));
                $destination = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['worker_id']));
                $status = $source->distributedSyncProgress($entry['external_source']['site_slug'], $this->sourceFence($recovery), 'status');
                $this->assertActive($recovery);
                abort_unless($status['state'] === 'running' && $status['phase'] === 'exported'
                    && ! $status['cancel_requested'] && ! $status['resolved']
                    && $status['size'] === $receipt['size'] && $status['sha256'] === $receipt['sha256'], 409);
                $site = Site::findOrFail($recovery->site_id);
                if ($entry['local_root_environment_id'] ?? null) {
                    app(SiteEnvironmentOperations::class)->assertWorkerGroupRoot($site, SiteEnvironment::findOrFail($entry['local_root_environment_id']), $destination);
                }
                ResourcePlans::checkEnvironment($destination, $entry['create']['resources'], $entry['name'], sizeId: $entry['create']['size_id'] ?? null);
                $this->advance($recovery, ['phase' => 'creating'], $authorize);
                try {
                    $payload = $entry['create'] + [
                        'slug' => $entry['slug'], 'auto_port' => true, 'port' => 0,
                        'admin_user' => $user, 'admin_email' => $email, 'admin_password' => $password,
                        'source' => 'seed', 'theme_seed' => [
                            'operation_id' => $recovery->id, 'size' => $receipt['size'], 'sha256' => $receipt['sha256'],
                            'source' => ['site_slug' => $entry['external_source']['site_slug'], 'environment' => $entry['external_source']['environment']],
                        ],
                    ];
                    $result = $destination->createSite($payload);
                    if (($result['theme_slug'] ?? null) !== $entry['create']['theme_slug']
                        || ($result['environment'] ?? null) !== $entry['name']
                        || ($result['source_site_slug'] ?? '') !== ($entry['create']['source_site_slug'] ?? '') || $result['status'] !== 'provisioning') {
                        throw new RuntimeException(Copy::text('messages.sites.environments.actions.seed-create-identity'));
                    }

                    return DB::transaction(function () use ($recovery, $entry, $result): SiteEnvironment {
                        $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
                        SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                        $this->assertActive($recovery);
                        $target = $site->environments()->lockForUpdate()->findOrFail($entry['environment_id']);
                        abort_unless(! $target->worker_claim_confirmed && $target->worker_action_pending === 'recovery:'.$recovery->id, 409);
                        $target->update(['worker_claim_confirmed' => true, 'port' => $result['port'], 'url' => $result['url'],
                            'status' => $result['status'], 'title' => $result['title'], 'error' => $result['error'], 'pending_url' => null]);
                        $recovery->update(['phase' => 'cleanup']);
                        $this->queue($recovery);

                        return $target;
                    });
                } catch (Throwable $exception) {
                    DB::transaction(function () use ($recovery): void {
                        $changed = SiteRecovery::whereKey($recovery->id)->where('operation_generation', $recovery->operation_generation)
                            ->whereIn('state', ['queued', 'running'])->where('phase', 'creating')
                            ->update(['state' => 'unknown', 'error' => Copy::text('messages.sites.environments.actions.seed-creation-unconfirmed')]);
                        if ($changed && ($failed = SiteRecovery::find($recovery->id))) {
                            app(AlertEvents::class)->operation($failed);
                        }
                    });
                    throw $exception;
                }
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.environments.actions.seed-processing'), previous: $exception);
        }
    }

    /**
     * Resume a seed whose create request went unanswered by asking the destination worker what happened.
     *
     * A matching site on the worker is adopted and cleanup continues; a missing site returns the
     * operation to the credentials step so the operator can submit them again.
     *
     * @param  SiteRecovery  $recovery  Seed left uncertain while creating its environment.
     * @return bool Whether the worker's site was adopted, rather than credentials being requested again.
     */
    public function resumeCreating(SiteRecovery $recovery): bool
    {
        try {
            return Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery): bool {
                $recovery = $recovery->fresh();
                abort_unless($recovery->kind === 'fresh' && $recovery->state === 'unknown' && $recovery->phase === 'creating', 409);
                $this->assertPlacement($recovery, requireReady: false);
                $entry = $recovery->environments[0];
                $destination = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['worker_id']));
                try {
                    $observed = $destination->getSite($entry['slug']);
                } catch (RuntimeException $exception) {
                    if ($exception->getCode() !== 404) {
                        throw $exception;
                    }
                    $observed = null;
                }
                if ($observed !== null && (($observed['theme_slug'] ?? null) !== $entry['create']['theme_slug']
                    || ($observed['environment'] ?? null) !== $entry['name']
                    || ($observed['source_site_slug'] ?? '') !== ($entry['create']['source_site_slug'] ?? ''))) {
                    throw OperationFailure::because(Problem::DestinationChanged, Copy::text('messages.sites.environments.actions.seed-create-identity'));
                }

                return DB::transaction(function () use ($recovery, $entry, $observed): bool {
                    $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
                    $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                    abort_unless($current->state === 'unknown' && $current->phase === 'creating'
                        && $current->operation_generation === $recovery->operation_generation && $site->emergency_stop_requested_at === null, 409);
                    $target = $site->environments()->lockForUpdate()->findOrFail($entry['environment_id']);
                    abort_unless(! $target->worker_claim_confirmed && $target->worker_action_pending === 'recovery:'.$recovery->id, 409);
                    if ($observed === null) {
                        $current->update(['state' => 'running', 'phase' => 'awaiting_credentials', ...OperationProblems::CLEARED]);

                        return false;
                    }
                    $target->update(['worker_claim_confirmed' => true, 'port' => $observed['port'], 'url' => $observed['url'],
                        'status' => $observed['status'], 'title' => $observed['title'] ?? $target->title, 'error' => $observed['error'] ?? null, 'pending_url' => null]);
                    $current->update(['state' => 'running', 'phase' => 'cleanup', ...OperationProblems::CLEARED]);
                    $this->queue($current);

                    return true;
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.environments.actions.seed-processing'), previous: $exception);
        }
    }

    /**
     * Queue an approved seed after commit, retaining inspection on dispatch failure.
     *
     * @param  SiteRecovery  $recovery  Current operation and generation.
     * @return void
     */
    public function queue(SiteRecovery $recovery): void
    {
        DB::afterCommit(function () use ($recovery): void {
            try {
                RunSiteRecovery::dispatch($recovery->id, $recovery->operation_generation);
            } catch (Throwable $exception) {
                report($exception);
                SiteRecovery::whereKey($recovery->id)->where('operation_generation', $recovery->operation_generation)
                    ->where('phase', $recovery->phase)->whereIn('state', ['queued', 'running'])->update([
                        'state' => 'unknown', 'error' => Copy::text('messages.sites.environments.actions.seed-queue-failed'),
                    ]);
            }
        });
    }

    /**
     * Release an inspected seed without allowing delayed uploads or creates to resume.
     *
     * @param  SiteRecovery  $recovery  Uncertain operation inspected by an operator.
     * @return void
     */
    public function release(SiteRecovery $recovery): void
    {
        try {
            Cache::lock('site-recovery:'.$recovery->id, 1100)->block(5, function () use ($recovery): void {
                DB::transaction(function () use ($recovery): void {
                    $site = Site::lockForUpdate()->findOrFail($recovery->site_id);
                    $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                    abort_unless($current->kind === 'fresh' && in_array($current->state, ['failed', 'unknown'], true)
                        && $site->emergency_stop_requested_at === null, 409);
                    $this->assertPlacement($current, requireReady: false);
                    $entry = $current->environments[0];
                    $members = $site->environments()->orderBy('id')->lockForUpdate()->get();
                    $target = $members->firstWhere('id', $entry['environment_id']);
                    abort_unless($target !== null, 409);
                    $destination = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['worker_id']));
                    try {
                        $observed = $destination->getSite($entry['slug']);
                    } catch (RuntimeException $exception) {
                        if ($exception->getCode() !== 404 || $target->worker_claim_confirmed) {
                            throw $exception;
                        }
                        $observed = null;
                    }
                    if ($observed !== null) {
                        abort_unless(in_array($observed['status'], ['ready', 'stopped', 'failed'], true)
                            && ($observed['theme_slug'] ?? null) === $entry['create']['theme_slug']
                            && ($observed['environment'] ?? null) === $entry['name']
                            && ($observed['source_site_slug'] ?? '') === ($entry['create']['source_site_slug'] ?? '')
                            && ($observed['resources'] ?? null) == $entry['create']['resources']
                            && (! isset($entry['create']['size_id']) || ($observed['size_id'] ?? null) === $entry['create']['size_id'])
                            && (! isset($entry['create']['public_url']) || $observed['url'] === $entry['create']['public_url'])
                            && (! $target->worker_claim_confirmed || ($target->url === $observed['url'] && $target->port === $observed['port'])), 409);
                        if ($entry['create']['managed_ingress'] ?? false) {
                            $target->url = $observed['url'];
                            $target->port = $observed['port'];
                            $this->assertManagedRoute($target, $entry);
                        }
                        $destination->deleteRestoreUpload($current->id);
                    } else {
                        abort_if(CloudflareRoute::where('site_environment_id', $target->id)->exists(), 409,
                            Copy::text('messages.sites.environments.actions.seed-routes-unresolved'));
                        if (is_array($current->routing['receipt'] ?? null)) {
                            $receipt = $current->routing['receipt'];
                            abort_if($destination->cancelThemeSeedUpload($current->id, $receipt['size'], $receipt['sha256']), 409,
                                Copy::text('messages.sites.environments.actions.seed-upload-active'));
                        }
                    }
                    $source = AerisWorker::forConnection(WorkerConnection::findOrFail($entry['external_source']['worker_connection_id']));
                    $fence = $this->sourceFence($current);
                    $source->distributedSyncFence($entry['external_source']['site_slug'], $fence, 'cancel');
                    $source->distributedSyncFence($entry['external_source']['site_slug'], $fence, 'release', inspected: true);
                    foreach ($members as $member) {
                        if ($member->id === $target->id) {
                            continue;
                        }
                        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($member->worker_connection_id));
                        $result = $worker->getSite($member->worker_site_slug);
                        abort_unless(in_array($result['status'], ['ready', 'stopped', 'failed'], true)
                            && $result['port'] === $member->port && $result['url'] === $member->url, 409);
                        if ($member->id === ($entry['local_root_environment_id'] ?? null)) {
                            abort_unless(($result['theme_slug'] ?? null) === $entry['create']['theme_slug']
                                && ($result['environment'] ?? null) === $member->name && empty($result['source_site_slug']), 409);
                        }
                        $member->update(['worker_action_pending' => null, 'status' => $result['status'], 'error' => $result['error'],
                            'status_revision' => $member->status_revision + 1]);
                    }
                    if ($observed === null) {
                        $target->deleteOrFail();
                    } else {
                        $target->update(['worker_claim_confirmed' => true, 'worker_action_pending' => null,
                            'status' => $observed['status'], 'url' => $observed['url'], 'port' => $observed['port'],
                            'pending_url' => null, 'error' => $observed['error'], 'status_revision' => $target->status_revision + 1]);
                    }
                    $current->update(['state' => 'cancelled', 'phase' => 'cancelled', 'finished_at' => now(),
                        'error' => Copy::text('messages.sites.environments.actions.seed-released')]);
                });
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.sites.environments.actions.seed-still-processing'), previous: $exception);
        }
    }

    /**
     * Require a confirmed managed route before releasing its environment.
     *
     * @param  SiteEnvironment  $target  Observed destination placement.
     * @param  array<string, mixed>  $entry  Approved destination identity.
     * @return void
     */
    private function assertManagedRoute(SiteEnvironment $target, array $entry): void
    {
        $routes = CloudflareRoute::with('deployment')->where('site_environment_id', $target->id)
            ->where('kind', 'site')->get();
        $hostname = parse_url($entry['create']['public_url'], PHP_URL_HOST);
        abort_unless($routes->count() === 1 && $routes->first()->hostname === $hostname
            && $routes->first()->origin === 'http://localhost:'.$target->port
            && $routes->first()->state === 'configured' && filled($routes->first()->dns_id)
            && $routes->first()->deployment?->worker_connection_id === $target->worker_connection_id, 409,
            Copy::text('messages.sites.environments.actions.seed-managed-route-unresolved'));
    }

    /**
     * Recheck the approved operation, placements, assignments and emergency state.
     *
     * @param  SiteRecovery  $recovery  Expected operation snapshot.
     * @return void
     */
    private function assertActive(SiteRecovery $recovery): void
    {
        $current = SiteRecovery::findOrFail($recovery->id);
        abort_unless(in_array($current->state, ['queued', 'running'], true), 409);
        $this->assertPlacement($recovery);
    }

    /**
     * Verify the immutable site and worker identities even during inspected release.
     *
     * @param  SiteRecovery  $recovery  Expected operation snapshot.
     * @param  bool  $requireReady  Require the recorded source to remain ready.
     * @return void
     */
    private function assertPlacement(SiteRecovery $recovery, bool $requireReady = true): void
    {
        $current = SiteRecovery::findOrFail($recovery->id);
        $site = Site::with('organization')->findOrFail($recovery->site_id);
        $members = $site->environments()->orderBy('id')->get();
        $entry = $recovery->environments[0];
        $source = $members->firstWhere('id', $entry['source_environment_id']);
        $target = $members->firstWhere('id', $entry['environment_id']);
        $localRoot = isset($entry['local_root_environment_id']) ? $members->firstWhere('id', $entry['local_root_environment_id']) : null;
        abort_unless($current->kind === 'fresh' && $current->operation_generation === $recovery->operation_generation
            && $current->state === $recovery->state && $current->phase === $recovery->phase
            && $current->environments === $recovery->environments && $current->routing === $recovery->routing
            && $current->destination_worker_id === $recovery->destination_worker_id && $site->emergency_stop_requested_at === null
            && $site->organization_id === $recovery->routing['organization_id']
            && $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all() === $recovery->routing['placement']
            && $members->every(fn ($member) => $member->worker_action_pending === 'recovery:'.$recovery->id
                && ! $member->worker_deletion_pending && ($member->id === $entry['environment_id'] || $member->worker_claim_confirmed))
            && $site->slug === $entry['create']['theme_slug']
            && $source && $source->name === $entry['external_source']['environment']
            && $source->worker_connection_id === $entry['external_source']['worker_connection_id']
            && $source->worker_site_slug === $entry['external_source']['site_slug'] && (! $requireReady || $source->status === 'ready')
            && $target && $target->name === $entry['name'] && $target->worker_connection_id === $entry['worker_id']
            && $target->worker_site_slug === $entry['slug'] && $target->resource_allocation == $entry['create']['resources']
            && (! isset($entry['local_root_environment_id']) || ($localRoot && $localRoot->id !== $target->id
                && $localRoot->worker_connection_id === $entry['worker_id']
                && $localRoot->worker_site_slug === ($entry['create']['source_site_slug'] ?? null)
                && (! $requireReady || $localRoot->status === 'ready')))
            && ($target->worker_claim_confirmed || $target->pending_url === ($entry['create']['public_url'] ?? null))
            && $site->organization !== null, 409);
        $workerIds = $members->pluck('worker_connection_id')->unique()->all();
        abort_unless($site->organization->workerAssignments()->whereIn('worker_connection_id', $workerIds)
            ->distinct()->count('worker_connection_id') === count($workerIds), 409);
    }

    /**
     * Persist progress only while the same approved operation remains active.
     *
     * @param  SiteRecovery  $recovery  Expected durable operation.
     * @param  array<string, mixed>  $attributes  Confirmed next phase.
     * @param  Closure|null  $authorize  Optional authorization under the same transaction.
     * @return void
     */
    private function advance(SiteRecovery $recovery, array $attributes, ?Closure $authorize = null): void
    {
        DB::transaction(function () use ($recovery, $attributes, $authorize): void {
            $authorize?->__invoke();
            Site::lockForUpdate()->findOrFail($recovery->site_id);
            SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
            $this->assertActive($recovery);
            $recovery->update($attributes);
        });
    }

    /**
     * Reconstruct the immutable worker source fence.
     *
     * @param  SiteRecovery  $recovery  Approved seed operation.
     * @return array<string, mixed> Worker fence identity.
     */
    private function sourceFence(SiteRecovery $recovery): array
    {
        $entry = $recovery->environments[0];

        return ['operation_id' => $recovery->id, 'role' => 'source',
            'source' => $entry['external_source']['environment'], 'destination' => $entry['name'],
            'source_slug' => $entry['external_source']['site_slug'], 'destination_slug' => $entry['slug'],
            'selection' => ['theme' => true]];
    }
}
