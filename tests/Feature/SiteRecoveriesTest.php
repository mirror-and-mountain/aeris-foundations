<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Backups\Jobs\RunSiteBackup;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\ServicePlanChange;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEditorAccess;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Sites\Jobs\RunSiteRecovery;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEmergencyStop;
use MM\Aeris\Sites\Services\SiteEnvironmentSync;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\Problem;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class SiteRecoveriesTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    private array $uploads = [];

    /**
     * Isolate private archives, queue dispatch and all remote traffic.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time(), 'user.password_confirmed_at' => time()]);
        config(['services.aeris_worker.local_portal_enabled' => true, 'aeris.users_enabled' => true,
            'aeris.user_site_provisioning_enabled' => true, 'queue.default' => 'database',
            'queue.connections.database.retry_after' => 1200]);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('local');
    }

    /**
     * Generic inspection cannot release an unresolved runtime migration.
     *
     * @return void
     */
    public function test_generic_recovery_cannot_clear_a_runtime_upgrade_fence(): void
    {
        [$site] = $this->site(true);
        $environment = $site->developmentEnvironment;
        $run = RuntimeUpgradeRun::forceCreate(['id' => '12345678-1234-4234-8234-123456789abc', 'site_id' => $site->id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => 'example', 'version' => 'v2', 'reference' => 'r2', 'previous_version' => 'v1',
            'previous_reference' => 'r1', 'placement' => [], 'state' => 'running', 'phase' => 'running']);
        $fence = 'runtime:'.$run->id;
        $environment->update(['worker_action_pending' => $fence]);
        $base = "/organizations/{$site->organization_id}/sites/{$site->id}";

        $this->post("$base/environments/{$environment->id}/recover", [
            'confirmation' => 'example', 'inspected' => '1',
        ])->assertStatus(409);
        $this->post("$base/release-action", [
            'confirmation' => 'example', 'inspected' => '1',
        ])->assertStatus(409);
        $this->assertSame($fence, $environment->fresh()->worker_action_pending);
        Http::assertNothingSent();
    }

    /**
     * Refuse a remote seed before contacting workers or reserving an address without Cloudflare.
     *
     * @return void
     */
    public function test_remote_seed_requires_cloudflare_before_worker_operations(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->withToken(ApiToken::issue('Provisioner', ['sites:write'], $site->organization_id)['secret']);
        $this->postJson("/api/v1/sites/{$site->id}/environment-seeds", [
            'name' => 'staging', 'worker_connection_id' => $worker->id, 'resource_disk_mb' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('public_url');
        $this->assertSame(1, $site->environments()->count());
        $this->assertFalse(SiteRecovery::where('site_id', $site->id)->exists());
        Http::assertNothingSent();
    }

    /**
     * Stage a remote theme without placing credentials in the operation journal.
     *
     * @return void
     */
    public function test_remote_theme_seed_is_fenced_verified_and_staged(): void
    {
        $this->mockManagedRouting(false);
        [$site, $user] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $bundle = 'theme seed bytes';
        $createTransactionLevel = null;
        $createPhase = null;
        $revokeBeforeCreate = false;
        $unsupportedWorker = null;
        Http::fake(function ($request, $options) use ($bundle, $site, $user, &$createTransactionLevel, &$createPhase, &$revokeBeforeCreate, &$unsupportedWorker) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'distributed_sync_supported' => true, 'theme_seed_supported' => ! str_contains($request->url(), $unsupportedWorker ?? 'never-matches'),
                    'resources' => array_replace($this->workerCapacity(), ['size_presets' => 'recommended'])]);
            }

            if (str_ends_with($request->url(), '/fence')) {
                return Http::response(['operation_id' => $request['operation_id'], 'state' => 'held',
                    'safety_backup_id' => '', 'safety_backup_missing' => false]);
            }
            if (str_ends_with($request->url(), '/release')) {
                return Http::response(['operation_id' => $request['fence']['operation_id'], 'state' => 'released',
                    'safety_backup_id' => '', 'safety_backup_missing' => false]);
            }
            if (str_ends_with($request->url(), '/seed-export') || str_ends_with($request->url(), '/status')) {
                if ($revokeBeforeCreate && str_ends_with($request->url(), '/status')) {
                    $user->update(['role' => PortalRole::ViewOnly]);
                    $revokeBeforeCreate = false;
                }

                return Http::response(['operation_id' => $request['operation_id'], 'state' => 'running',
                    'phase' => 'exported', 'size' => strlen($bundle), 'sha256' => hash('sha256', $bundle),
                    'error' => null, 'cancel_requested' => false, 'resolved' => false]);
            }
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/bundle')) {
                fwrite($options['sink'], $bundle);

                return Http::response('', 200);
            }
            if ($request->method() === 'PUT' && str_ends_with($request->url(), '/bundle')) {
                return Http::response(['operation_id' => basename(dirname($request->url())), 'size' => strlen($bundle),
                    'sha256' => hash('sha256', $bundle)]);
            }
            if ($request->method() === 'DELETE' && str_ends_with($request->url(), '/bundle')) {
                return Http::response('', 204);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/v1/sites')) {
                $createTransactionLevel = DB::transactionLevel();
                $createPhase = SiteRecovery::where('site_id', $site->id)->where('kind', 'fresh')->firstOrFail()->phase;

                return Http::response(['application' => 'meros', 'slug' => $request['slug'], 'theme_slug' => $request['theme_slug'],
                    'environment' => $request['environment'], 'title' => $request['title'], 'port' => 18090,
                    'url' => $request['public_url'], 'status' => 'provisioning', 'resources' => $request['resources']], 202);
            }

            return Http::response([], 404);
        });
        $this->actingAs($user, 'web')->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")
            ->assertOk()->assertSee('Destination')->assertSee('The theme will be prepared first');
        $this->withToken(ApiToken::issue('Provisioner', ['sites:write'], $site->organization_id)['secret']);
        $base = "/api/v1/sites/{$site->id}";
        foreach (['source.example.test', 'destination.example.test'] as $unsupportedWorker) {
            $this->getJson("$base/environments/capacity?name=staging&worker_connection_id={$worker->id}")
                ->assertUnprocessable()->assertJsonValidationErrors('worker');
        }
        $unsupportedWorker = null;
        $this->getJson("$base/environments/capacity?name=staging&worker_connection_id={$worker->id}")
            ->assertOk()->assertJsonMissingPath('new_site')->assertJsonMissingPath('profiles')
            ->assertJsonPath('sizes.0.id', 'basic')->assertJsonPath('sizes.0.available', true);
        $unassigned = $this->worker('Unassigned');
        $this->postJson("$base/environment-seeds", ['name' => 'staging', 'worker_connection_id' => $unassigned->id, 'resource_disk_mb' => 0])->assertNotFound();
        $seedId = $this->postJson("$base/environments", ['name' => 'staging', 'worker_connection_id' => $worker->id,
            'size_id' => 'basic', 'uptime_enabled' => true])
            ->assertAccepted()->assertJsonPath('data.kind', 'fresh')->json('data.id');
        $this->assertSame('Basic', $site->environments()->where('name', 'staging')->firstOrFail()->size_snapshot['name']);
        $this->assertSame('basic', $site->environments()->where('name', 'staging')->firstOrFail()->size_snapshot['id']);
        $this->assertTrue($site->environments()->where('name', 'staging')->firstOrFail()->uptime_enabled);
        $seed = SiteRecovery::findOrFail($seedId);
        $result = app(SiteRecoveries::class)->reconcile($seed->fresh());
        $this->assertSame('awaiting_credentials', $result->phase);
        $this->assertSame('running', $result->state);
        $this->assertSame(['size' => strlen($bundle), 'sha256' => hash('sha256', $bundle)], $result->routing['receipt']);
        $this->assertSame('recovery:'.$result->id, $site->rootEnvironment->fresh()->worker_action_pending);
        $this->assertSame('recovery:'.$result->id, $site->environments()->where('name', 'staging')->firstOrFail()->worker_action_pending);
        $this->assertStringNotContainsString('password', json_encode($result->toArray(), JSON_THROW_ON_ERROR));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/seed-export') && $request['selection']['theme'] === true);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/v1/restores/'.$result->id.'/bundle'));
        $this->actingAs($user, 'web')->get("/organizations/{$site->organization_id}/sites/{$site->id}")
            ->assertOk()->assertSee('The theme is ready')->assertSee('data-seed-credentials', false);
        $this->postJson("$base/environment-seeds/{$result->id}/pause")->assertOk()->assertJsonPath('data.state', 'unknown');
        $this->postJson("$base/environment-seeds/{$result->id}/resume", ['confirmation' => 'inspect'])->assertOk()->assertJsonPath('data.state', 'running');
        $password = 'private-password-123';
        $createUrl = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/remote-seeds/{$result->id}/create";
        $revokeBeforeCreate = true;
        $this->actingAs($user, 'web')->post($createUrl, ['admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => $password, 'password_confirmation' => $password])->assertForbidden();
        $this->assertSame('awaiting_credentials', $result->fresh()->phase);
        $this->assertNull($createTransactionLevel);
        $user->update(['role' => PortalRole::OrganizationManager]);
        $user->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        $baselineTransactionLevel = DB::transactionLevel();
        $this->actingAs($user, 'web')->post($createUrl, ['admin_user' => 'admin',
            'admin_email' => 'admin@example.test', 'password' => $password, 'password_confirmation' => $password])
            ->assertRedirect()->assertSessionHasNoErrors()->assertDontSee($password);
        $this->assertSame($baselineTransactionLevel, $createTransactionLevel);
        $this->assertSame('creating', $createPhase);
        $target = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertTrue($target->worker_claim_confirmed);
        $this->assertSame('cleanup', $result->fresh()->phase);
        $this->assertStringNotContainsString('private-password-123', json_encode($result->fresh()->toArray(), JSON_THROW_ON_ERROR));
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/sites')
            && $request['source'] === 'seed' && $request['admin_password'] === 'private-password-123');
        $entries = $result->fresh()->environments;
        $entries[0]['create']['managed_ingress'] = true;
        $entries[0]['create']['public_url'] = $target->url;
        $result->update(['environments' => $entries]);
        try {
            app(SiteRecoveries::class)->reconcile($result->fresh());
            $this->fail('A missing managed route must not be reported as published.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('cleanup', $result->fresh()->phase);
        $this->assertNotNull($target->fresh()->worker_action_pending);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'destination', 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32), 'name' => 'Destination',
        ]);
        $deployment->routes()->create(['site_environment_id' => $target->id, 'kind' => 'site',
            'hostname' => parse_url($target->url, PHP_URL_HOST), 'origin' => 'http://localhost:'.$target->port, 'state' => 'configured',
            'dns_id' => str_repeat('c', 32)]);
        $completed = app(SiteRecoveries::class)->reconcile($result->fresh());
        $this->assertSame('complete', $completed->phase);
        $this->assertSame('ready', $completed->state);
        $this->assertNull($target->fresh()->worker_action_pending);
    }

    /**
     * Fresh remote creation can attach to an existing verified worker-local group.
     *
     * @return void
     */
    public function test_remote_theme_seed_joins_existing_worker_group_without_another_site_slot(): void
    {
        $this->mockManagedRouting();
        [$site, $user] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_connection_id' => $worker->id,
            'worker_site_slug' => 'remote-stage', 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'http://localhost:18083', 'resource_allocation' => ResourceAllocations::defaults('staging')]);
        $bundle = 'theme seed bytes';
        Http::fake(function ($request, $options) use ($site, $stage, $bundle) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'distributed_sync_supported' => true, 'theme_seed_supported' => true, 'theme_seed_group_supported' => true,
                    'resources' => array_replace($this->workerCapacity(), ['size_presets' => 'recommended',
                        'site_limit' => 1, 'sites_reserved' => 1, 'sites_remaining' => 0])]);
            }
            if (str_ends_with($url, '/v1/sites/'.$stage->worker_site_slug)) {
                return Http::response(['application' => 'meros', 'slug' => $stage->worker_site_slug, 'title' => 'Example', 'port' => $stage->port,
                    'url' => $stage->url, 'status' => 'ready', 'theme_slug' => $site->slug, 'environment' => $stage->name]);
            }
            if (str_ends_with($url, '/fence') || str_ends_with($url, '/release')) {
                return Http::response(['operation_id' => $request['operation_id'] ?? $request['fence']['operation_id'],
                    'state' => str_ends_with($url, '/release') ? 'released' : 'held', 'safety_backup_id' => '', 'safety_backup_missing' => false]);
            }
            if (str_ends_with($url, '/seed-export') || str_ends_with($url, '/status')) {
                return Http::response(['operation_id' => $request['operation_id'], 'state' => 'running',
                    'phase' => 'exported', 'size' => strlen($bundle), 'sha256' => hash('sha256', $bundle),
                    'error' => null, 'cancel_requested' => false, 'resolved' => false]);
            }
            if ($request->method() === 'GET' && str_ends_with($url, '/bundle')) {
                fwrite($options['sink'], $bundle);

                return Http::response('');
            }
            if ($request->method() === 'PUT' && str_ends_with($url, '/bundle')) {
                return Http::response(['operation_id' => basename(dirname($url)), 'size' => strlen($bundle), 'sha256' => hash('sha256', $bundle)]);
            }
            if ($request->method() === 'DELETE' && str_ends_with($url, '/bundle')) {
                return Http::response('', 204);
            }
            if ($request->method() === 'POST' && str_ends_with($url, '/v1/sites')) {
                return Http::response(['application' => 'meros', 'slug' => $request['slug'], 'theme_slug' => $request['theme_slug'],
                    'source_site_slug' => $request['source_site_slug'], 'environment' => $request['environment'],
                    'title' => $request['title'], 'port' => 18090, 'url' => $request['public_url'],
                    'status' => 'provisioning', 'resources' => $request['resources']], 202);
            }

            return Http::response([], 404);
        });
        $this->actingAs($user, 'web')->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")
            ->assertOk()->assertSee('Destination');
        $this->withToken(ApiToken::issue('Provisioner', ['sites:write'], $site->organization_id)['secret']);
        $base = "/api/v1/sites/{$site->id}";
        $this->getJson("$base/environments/capacity?name=production&worker_connection_id={$worker->id}")
            ->assertOk()->assertJsonMissingPath('new_site');
        $seedId = $this->postJson("$base/environment-seeds", ['name' => 'production', 'worker_connection_id' => $worker->id, 'resource_disk_mb' => 0])
            ->assertAccepted()->json('data.id');
        $seed = app(SiteRecoveries::class)->reconcile(SiteRecovery::findOrFail($seedId));
        $this->assertSame('awaiting_credentials', $seed->phase);
        $this->postJson("$base/environment-seeds/$seedId/create", ['admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'private-password-123', 'password_confirmation' => 'private-password-123'])->assertAccepted();
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/sites')
            && $request['source_site_slug'] === $stage->worker_site_slug && $request['source'] === 'seed');
        $this->assertSame('ready', app(SiteRecoveries::class)->reconcile($seed->fresh())->state);
    }

    /**
     * Do not release a seed while an interrupted upload may still publish.
     *
     * @return void
     */
    public function test_remote_seed_release_waits_for_upload_drain_and_fences_late_uploads(): void
    {
        [$site] = $this->site(true);
        $source = $site->rootEnvironment;
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $allocation = ResourceAllocations::defaults('staging');
        $target = $site->environments()->create(['name' => 'staging', 'worker_connection_id' => $worker->id,
            'worker_site_slug' => 'example-stage', 'worker_claim_confirmed' => false, 'status' => 'provisioning', 'resource_allocation' => $allocation]);
        $members = $site->environments()->orderBy('id')->get();
        $seed = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'fresh', 'state' => 'unknown', 'phase' => 'transferring',
            'destination_worker_id' => $worker->id, 'operation_generation' => 0,
            'environments' => [['environment_id' => $target->id, 'name' => 'staging', 'slug' => 'example-stage',
                'worker_id' => $worker->id, 'source_environment_id' => $source->id,
                'external_source' => ['site_slug' => $source->worker_site_slug, 'environment' => $source->name,
                    'worker_connection_id' => $source->worker_connection_id],
                'create' => ['application' => 'meros', 'theme_slug' => $site->slug, 'resources' => $allocation]]],
            'routing' => ['organization_id' => $site->organization_id,
                'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all(),
                'receipt' => ['size' => 12, 'sha256' => str_repeat('a', 64)]]]);
        $site->environments()->update(['worker_action_pending' => 'recovery:'.$seed->id]);
        $draining = true;
        Http::fake(function ($request) use (&$draining, $seed, $source) {
            if (str_ends_with($request->url(), '/seed-cancel')) {
                return Http::response(['operation_id' => $seed->id, 'active' => $draining]);
            }
            if (str_ends_with($request->url(), '/cancel') || str_ends_with($request->url(), '/release')) {
                return Http::response(['operation_id' => $seed->id,
                    'state' => str_ends_with($request->url(), '/release') ? 'released' : 'held',
                    'safety_backup_id' => '', 'safety_backup_missing' => false]);
            }
            if (str_contains($request->url(), 'destination.example.test')) {
                return Http::response([], 404);
            }

            return Http::response(['application' => 'meros', 'slug' => $source->worker_site_slug, 'title' => 'Example', 'port' => $source->port,
                'url' => $source->url, 'status' => 'ready']);
        });
        $this->withToken(ApiToken::issue('Provisioner', ['sites:write'], $site->organization_id)['secret']);
        $url = "/api/v1/sites/{$site->id}/environment-seeds/{$seed->id}/release";
        $this->postJson($url, ['confirmation' => 'release', 'inspected' => true])->assertConflict();
        $this->assertSame('unknown', $seed->fresh()->state);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/distributed-sync/release'));
        $draining = false;
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'destination', 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32), 'name' => 'Destination',
        ]);
        $route = $deployment->routes()->create(['site_environment_id' => $target->id, 'kind' => 'site',
            'hostname' => 'staging.example.test', 'origin' => 'http://localhost:18090', 'state' => 'error']);
        $this->postJson($url, ['confirmation' => 'release', 'inspected' => true])->assertConflict();
        $this->assertModelExists($route);
        $this->assertModelExists($target);
        $route->delete();
        $source->update(['status' => 'stopped']);
        $this->postJson($url, ['confirmation' => 'release', 'inspected' => true])->assertOk()->assertJsonPath('data.state', 'cancelled');
        $this->assertModelMissing($target);
        $this->assertNull($source->fresh()->worker_action_pending);
        $this->assertSame('ready', $source->fresh()->status);
    }

    /**
     * An unconfirmed fresh creation is never replayed with new credentials; resuming asks the worker
     * and returns to the credentials step only once the worker confirms no site was created.
     *
     * @return void
     */
    public function test_uncertain_remote_creation_resumes_only_after_the_worker_confirms_no_site(): void
    {
        $siteStatus = 500;
        [$site, $seed, $target] = $this->stagedSeed();
        Http::fake(function ($request) use ($seed, &$siteStatus) {
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/v1/sites/example-stage')) {
                return Http::response([], $siteStatus);
            }
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => array_replace($this->workerCapacity(), ['size_presets' => 'recommended'])]);
            }
            if (str_ends_with($request->url(), '/status')) {
                return Http::response(['operation_id' => $seed->id, 'state' => 'running', 'phase' => 'exported',
                    'size' => 12, 'sha256' => str_repeat('a', 64), 'error' => null, 'cancel_requested' => false, 'resolved' => false]);
            }

            return Http::response([], 500);
        });
        $this->withToken(ApiToken::issue('Provisioner', ['sites:write'], $site->organization_id)['secret']);
        $url = "/api/v1/sites/{$site->id}/environment-seeds/{$seed->id}";
        $credentials = ['admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'private-password-123', 'password_confirmation' => 'private-password-123'];
        $this->postJson($url.'/create', $credentials)->assertConflict();
        $this->assertSame('unknown', $seed->fresh()->state);
        $this->assertSame('creating', $seed->fresh()->phase);
        $this->postJson($url.'/create', $credentials)->assertConflict();
        $this->postJson($url.'/resume', ['confirmation' => 'inspect'])->assertConflict();
        $this->assertSame('unknown', $seed->fresh()->state);
        $this->assertStringNotContainsString($credentials['password'], json_encode($seed->fresh()->toArray(), JSON_THROW_ON_ERROR));
        $siteStatus = 404;
        $this->postJson($url.'/resume', ['confirmation' => 'inspect'])->assertOk();
        $this->assertSame('running', $seed->fresh()->state);
        $this->assertSame('awaiting_credentials', $seed->fresh()->phase);
        $this->assertFalse($target->fresh()->worker_claim_confirmed);
        Http::assertSentCount(5);
    }

    /**
     * Adopt the worker's site when a resumed creation finds it was created after all.
     *
     * @return void
     */
    public function test_resuming_an_unconfirmed_creation_adopts_the_matching_worker_site(): void
    {
        [$site, $seed, $target] = $this->stagedSeed();
        $seed->update(['state' => 'unknown', 'phase' => 'creating', 'error' => 'Environment creation was not confirmed.']);
        Http::fake(fn ($request) => str_ends_with($request->url(), '/v1/sites/example-stage')
            ? Http::response(['application' => 'meros', 'slug' => 'example-stage', 'title' => 'Example', 'port' => 18091,
                'url' => 'http://localhost:18091', 'status' => 'provisioning', 'theme_slug' => $site->slug, 'environment' => 'staging'])
            : Http::response([], 404));
        Queue::fake();
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/recoveries/{$seed->id}/resume", ['confirmation' => 'inspect'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['running', 'cleanup', null], [$seed->fresh()->state, $seed->fresh()->phase, $seed->fresh()->error]);
        $this->assertTrue($target->fresh()->worker_claim_confirmed);
        $this->assertSame(18091, $target->fresh()->port);
        Queue::assertPushed(RunSiteRecovery::class);
    }

    /**
     * Stage a fresh seed that is waiting for credentials on a destination worker.
     *
     * @return array{0: Site, 1: SiteRecovery, 2: SiteEnvironment} Site, seed and unconfirmed target environment.
     */
    private function stagedSeed(): array
    {
        [$site] = $this->site(true);
        $source = $site->rootEnvironment;
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $allocation = ResourceAllocations::defaults('staging');
        $target = $site->environments()->create(['name' => 'staging', 'worker_connection_id' => $worker->id,
            'worker_site_slug' => 'example-stage', 'worker_claim_confirmed' => false, 'status' => 'provisioning', 'resource_allocation' => $allocation]);
        $members = $site->environments()->orderBy('id')->get();
        $seed = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'fresh', 'state' => 'running', 'phase' => 'awaiting_credentials',
            'destination_worker_id' => $worker->id, 'operation_generation' => 0,
            'environments' => [['environment_id' => $target->id, 'name' => 'staging', 'slug' => 'example-stage',
                'worker_id' => $worker->id, 'source_environment_id' => $source->id,
                'external_source' => ['site_slug' => $source->worker_site_slug, 'environment' => $source->name,
                    'worker_connection_id' => $source->worker_connection_id],
                'create' => ['application' => 'meros', 'theme_slug' => $site->slug, 'environment' => 'staging', 'title' => $site->title,
                    'managed_ingress' => false, 'resources' => $allocation]]],
            'routing' => ['organization_id' => $site->organization_id,
                'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all(),
                'receipt' => ['size' => 12, 'sha256' => str_repeat('a', 64)]]]);
        $site->environments()->update(['worker_action_pending' => 'recovery:'.$seed->id]);

        return [$site, $seed, $target];
    }

    /**
     * Report an open development editor without reserving a remote environment.
     *
     * @param  bool  $api  Exercise the API instead of the browser form.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_remote_seed_reports_open_theme_editor_without_reserving_an_environment(bool $api): void
    {
        $this->mockManagedRouting();
        [$site, $user] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'distributed_sync_supported' => true, 'theme_seed_supported' => true, 'theme_editor_supported' => true,
                    'resources' => array_replace($this->workerCapacity(), ['size_presets' => 'recommended'])]);
            }
            if (str_ends_with($request->url(), '/theme-editor')) {
                return Http::response(['state' => 'ready', 'theme_path' => '/var/www/html/public/wp-content/themes/example',
                    'browser_available' => true, 'desktop_available' => false, 'ssh_host' => 'worker.example.test',
                    'error' => null, 'browser_unavailable_reason' => null, 'desktop_unavailable_reason' => null]);
            }

            return Http::response([], 404);
        });
        $input = ['name' => 'staging', 'worker_connection_id' => $worker->id, 'resource_disk_mb' => 0];
        $message = config('aeris-copy.messages.workers.transport.close-theme-editing-in-the-development-environment');
        if ($api) {
            $this->withToken(ApiToken::issue('Provisioner', ['sites:write'], $site->organization_id)['secret']);
            $this->postJson("/api/v1/sites/{$site->id}/environment-seeds", $input)
                ->assertConflict()->assertJsonPath('message', $message)->assertJsonPath('errors.worker.0', $message);
        } else {
            $form = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/create";
            $this->actingAs($user, 'web')->from($form)->post(
                "/organizations/{$site->organization_id}/sites/{$site->id}/environments/remote-seeds", $input,
            )->assertRedirect($form)->assertSessionHasErrors(['worker' => $message])
                ->assertSessionHasInput('name', 'staging')->assertSessionHasInput('worker_connection_id', $worker->id);
            $this->get($form)->assertOk()->assertSee($message)->assertSee("worker: '{$worker->id}'", false);
        }

        $this->assertSame(1, $site->environments()->count());
        $this->assertNull($site->rootEnvironment->fresh()->worker_action_pending);
        $this->assertFalse(SiteRecovery::where('site_id', $site->id)->exists());
        Queue::assertNothingPushed();
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * A queue outage must leave an inspectable reservation and report failure.
     *
     * @return void
     */
    public function test_remote_seed_queue_failure_is_reported_and_reserved(): void
    {
        $this->mockManagedRouting();
        [$site, $user] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        Http::fake(fn () => Http::response(['service' => 'aeris-worker', 'api_version' => '1',
            'distributed_sync_supported' => true, 'theme_seed_supported' => true,
            'resources' => array_replace($this->workerCapacity(), ['size_presets' => 'recommended'])]));
        Queue::shouldReceive('push')->andThrow(new RuntimeException('Queue unavailable'));
        $this->withToken(ApiToken::issue('Provisioner', ['sites:write'], $site->organization_id)['secret']);
        $this->postJson("/api/v1/sites/{$site->id}/environment-seeds", [
            'name' => 'staging', 'worker_connection_id' => $worker->id, 'resource_disk_mb' => 0,
        ])->assertConflict()->assertSee('could not be queued');
        $seed = SiteRecovery::where('site_id', $site->id)->where('kind', 'fresh')->firstOrFail();
        $this->assertSame('unknown', $seed->state);
        $this->assertSame('recovery:'.$seed->id, $site->rootEnvironment->fresh()->worker_action_pending);
        $this->postJson("/api/v1/sites/{$site->id}/environment-seeds/{$seed->id}/resume", ['confirmation' => 'inspect'])
            ->assertConflict()->assertJsonPath('data.state', 'unknown');
        $this->actingAs($user, 'web')->post("/organizations/{$site->organization_id}/sites/{$site->id}/recoveries/{$seed->id}/resume",
            ['confirmation' => 'inspect'])->assertRedirect()->assertSessionHasErrors('recovery')->assertSessionMissing('status');
        $this->assertSame('unknown', $seed->fresh()->state);
    }

    /**
     * Browser preparation reports queue failures after the authorization transaction commits.
     *
     * @return void
     */
    public function test_remote_seed_queue_failure_is_reported_in_browser(): void
    {
        $this->mockManagedRouting();
        [$site, $user] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        Http::fake(fn () => Http::response(['service' => 'aeris-worker', 'api_version' => '1',
            'distributed_sync_supported' => true, 'theme_seed_supported' => true,
            'resources' => array_replace($this->workerCapacity(), ['size_presets' => 'recommended'])]));
        Queue::shouldReceive('push')->andThrow(new RuntimeException('Queue unavailable'));
        $this->actingAs($user, 'web')->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/remote-seeds", [
            'name' => 'staging', 'worker_connection_id' => $worker->id, 'resource_disk_mb' => 0,
        ])->assertRedirect()->assertSessionHasErrors('worker')->assertSessionMissing('status');
        $seed = SiteRecovery::where('site_id', $site->id)->where('kind', 'fresh')->firstOrFail();
        $this->assertSame('unknown', $seed->state);
        $this->assertSame('recovery:'.$seed->id, $site->rootEnvironment->fresh()->worker_action_pending);
    }

    /**
     * Render immutable storage destinations consistently without exposing native handles.
     *
     * @return void
     */
    public function test_backup_table_shows_each_saved_storage_location_after_the_default_changes(): void
    {
        [$site] = $this->site();
        $this->backup($site);
        $account = str_repeat('a', 32);
        $firstId = hash('sha256', $account.'/first-bucket');
        $secondId = hash('sha256', $account.'/second-bucket');
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'synthetic-token'],
            'settings' => ['connected' => true, 'account_id' => $account, 'storage_enabled' => false,
                'r2_profiles' => [
                    $firstId => ['account_id' => $account, 'bucket' => 'first-bucket'],
                    $secondId => ['account_id' => $account, 'bucket' => 'second-bucket'],
                ]]]);
        $remote = $this->backup($site);
        $remote->update(['storage_disk' => 'aeris-r2:'.$firstId]);
        $remoteSecond = $this->backup($site);
        $remoteSecond->update(['storage_disk' => 'aeris-r2:'.$secondId]);
        $other = $this->backup($site);
        $other->update(['storage_disk' => 'archives']);
        config(['aeris.backup_disk' => 'changed-default']);

        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('Location')->assertSee('Cloudflare R2')->assertSee('first-bucket')->assertSee('second-bucket')
            ->assertSee('Aeris storage (local)')
            ->assertSee('Aeris storage (archives)')->assertDontSeeText('aeris-r2:'.$firstId)
            ->assertDontSee('Aeris storage (changed-default)');
        Http::assertNothingSent();
    }

    /**
     * Snapshot each site's selected location at reservation time without changing older backups.
     *
     * @return void
     */
    public function test_site_backup_reservations_follow_location_changes(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $first = 'aeris-r2:'.str_repeat('a', 64);
        $second = 'aeris-r2:'.str_repeat('b', 64);
        $storage = Mockery::mock(CloudflareR2Storage::class);
        $storage->shouldReceive('locations')->andReturn([$first => 'First', $second => 'Second']);
        $storage->shouldReceive('owns')->andReturnUsing(fn (string $handle): bool => str_starts_with($handle, 'aeris-r2:'));
        $storage->shouldReceive('assertPrivate')->twice()->with($first);
        $storage->shouldReceive('assertPrivate')->once()->with($second);
        $storage->shouldReceive('disk')->twice()->with($first)->andReturn(Storage::disk('local'));
        $storage->shouldReceive('disk')->once()->with($second)->andReturn(Storage::disk('local'));
        $this->app->instance(CloudflareR2Storage::class, $storage);

        $site->update(['backup_location' => $first]);
        $sync = new SiteSyncRun;
        $sync->id = '11111111-1111-4111-8111-111111111111';
        $environment->update(['worker_action_pending' => 'sync:'.$sync->id]);
        $firstBackup = app(SiteBackups::class)->reserveForSync($environment, $sync);
        $production = $site->environments()->create([
            'name' => 'production', 'worker_site_slug' => 'example-production',
            'worker_connection_id' => $environment->worker_connection_id, 'status' => 'ready',
            'worker_action_pending' => 'sync:'.$sync->id,
        ]);
        $productionBackup = app(SiteBackups::class)->reserveForSync($production, $sync);
        $site->update(['backup_location' => $second]);
        $sync->id = '22222222-2222-4222-8222-222222222222';
        $environment->update(['worker_action_pending' => 'sync:'.$sync->id]);
        $secondBackup = app(SiteBackups::class)->reserveForSync($environment, $sync);

        $this->assertSame($first, $firstBackup->fresh()->storage_disk);
        $this->assertSame($first, $productionBackup->fresh()->storage_disk);
        $this->assertSame($second, $secondBackup->fresh()->storage_disk);
        $site->update(['backup_location' => 'aeris-r2:'.str_repeat('c', 64)]);
        $this->expectException(RuntimeException::class);
        app(SiteBackups::class)->reserveForSync($environment, $sync);
    }

    /**
     * Use the same selected destination for manual, recovery, and runtime snapshots.
     *
     * @return void
     */
    public function test_other_backup_reservations_use_the_site_location(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $environment = $site->developmentEnvironment;
        $location = 'aeris-r2:'.str_repeat('a', 64);
        $site->update(['backup_location' => $location]);
        $storage = Mockery::mock(CloudflareR2Storage::class);
        $storage->shouldReceive('locations')->andReturn([$location => 'Bucket']);
        $storage->shouldReceive('owns')->andReturnUsing(fn (string $handle): bool => str_starts_with($handle, 'aeris-r2:'));
        $storage->shouldReceive('assertPrivate')->times(3)->with($location);
        $storage->shouldReceive('disk')->times(3)->with($location)->andReturn(Storage::disk('local'));
        $this->app->instance(CloudflareR2Storage::class, $storage);

        $manual = app(SiteBackups::class)->queue($environment);
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'restore', 'environments' => [], 'routing' => []]);
        $environment->update(['worker_action_pending' => 'recovery:'.$recovery->id]);
        $safety = app(SiteBackups::class)->reserveForRecovery($environment, $recovery);
        $run = RuntimeUpgradeRun::create([
            'organization_id' => $site->organization_id, 'site_id' => $site->id, 'site_environment_id' => $environment->id,
            'worker_connection_id' => $environment->worker_connection_id, 'worker_site_slug' => $environment->worker_site_slug,
            'version' => '2', 'reference' => 'new', 'previous_version' => '1', 'previous_reference' => 'old',
            'placement' => [], 'state' => 'reserved', 'phase' => 'reserved',
        ]);
        $runtime = app(SiteBackups::class)->reserveForRuntimeUpgrade($run);

        $this->assertSame($location, $manual->storage_disk);
        $this->assertSame($location, $safety->storage_disk);
        $this->assertSame($location, $runtime->storage_disk);
    }

    /**
     * Verify same-site authorization, safety sequencing and exact raw upload contents.
     *
     * @return void
     */

    /**
     * Restore legacy local and remote archives while creating remote safety snapshots.
     *
     * @return void
     */
    public function test_configured_stream_disk_preserves_legacy_backups_and_supports_recovery(): void
    {
        [$site] = $this->site();
        $legacy = $this->backup($site)->fresh();
        $this->assertSame('local', $legacy->storage_disk);
        $remote = Storage::fake('archives');
        config(['filesystems.disks.archives' => ['driver' => 'remote-test']]);
        $proxy = Mockery::mock($remote);
        $proxy->shouldReceive('path')->never();
        $proxy->shouldReceive('writeStream')->andReturnUsing(function ($path, $stream, $options) use ($remote) {
            $reopened = fopen(stream_get_meta_data($stream)['uri'], 'rb');
            $this->assertIsResource($reopened);
            try {
                return $remote->writeStream($path, $reopened, $options);
            } finally {
                fclose($reopened);
            }
        });
        $proxy->shouldReceive('readStream')->andReturnUsing(function ($path) use ($remote) {
            $bytes = $remote->get($path);
            [$reader, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            fwrite($writer, $bytes);
            fclose($writer);

            return $reader;
        });
        Storage::set('archives', $proxy);
        config(['aeris.backup_disk' => 'archives']);
        $this->fakeWorkers($site);

        $first = app(SiteRecoveries::class)->restore($site, $legacy, 'development');
        $this->complete($first);
        $this->assertSame('ready', $first->fresh()->state);
        $safety = SiteBackup::where('site_recovery_id', $first->id)->firstOrFail();
        $this->assertSame('archives', $safety->storage_disk);
        $this->assertSame('private', $remote->getVisibility('site-backups/'.$safety->id.'.tar.gz'));
        $this->assertSame('full backup bytes', $remote->get('site-backups/'.$safety->id.'.tar.gz'));

        $second = app(SiteRecoveries::class)->restore($site->fresh(), $safety, 'development');
        $this->complete($second);
        $this->assertSame('ready', $second->fresh()->state);
        $this->assertSame(['full backup bytes', 'full backup bytes'], $this->uploads);
        app(SiteBackups::class)->delete($legacy);
        app(SiteBackups::class)->delete($safety);
        Storage::disk('local')->assertMissing('site-backups/'.$legacy->id.'.tar.gz');
        $remote->assertMissing('site-backups/'.$safety->id.'.tar.gz');
    }

    /**
     * Reject a corrupt stored remote archive before reserving any restore.
     *
     * @return void
     */
    public function test_remote_archive_integrity_failure_fences_restore(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
        $remote = Storage::fake('archives');
        config(['filesystems.disks.archives' => ['driver' => 'remote-test']]);
        $backup->update(['storage_disk' => 'archives']);
        $remote->put('site-backups/'.$backup->id.'.tar.gz', 'corrupt backup bytes');
        try {
            app(SiteRecoveries::class)->restore($site, $backup, 'development');
            $this->fail('Corrupt remote archives must not be restored.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('integrity validation', $exception->getMessage());
        }
        $this->assertDatabaseCount('site_recoveries', 0);
        Http::assertNothingSent();
    }

    /**
     * Do not substitute local storage when a saved remote disk disappears.
     *
     * @return void
     */
    public function test_saved_disk_must_remain_configured(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
        $backup->update(['storage_disk' => 'removed-disk']);
        try {
            app(SiteBackups::class)->openVerified($backup);
            $this->fail('A missing saved disk must not fall back to local.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('removed-disk', $exception->getMessage());
        }
        try {
            app(SiteBackups::class)->delete($backup);
            $this->fail('Deletion must retain the record when its disk is missing.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('removed-disk', $exception->getMessage());
        }
        $this->assertModelExists($backup);
        Storage::disk('local')->assertExists('site-backups/'.$backup->id.'.tar.gz');
    }

    /**
     * Refuse symbolic links in local backup archive keys.
     *
     * @return void
     */
    public function test_local_backup_symlink_cannot_be_restored(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
        $disk = Storage::disk('local');
        $key = 'site-backups/'.$backup->id.'.tar.gz';
        $disk->put('site-backups/other', 'full backup bytes');
        $disk->delete($key);
        symlink($disk->path('site-backups/other'), $disk->path($key));
        try {
            app(SiteBackups::class)->openVerified($backup);
            $this->fail('Symlinked archives must not be opened.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('symbolic link', $exception->getMessage());
        } finally {
            unlink($disk->path($key));
        }
    }

    /**
     * Reject forged cross-site backups, worker overrides and unprivileged members.
     *
     * @return void
     */

    /**
     * Verify overwrites and creation use the same complete snapshot pipeline.
     *
     * @return void
     */
    public function test_clone_creates_an_unused_slot_and_overwrites_an_existing_slot_with_safety_backup(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/clone";
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite'])->assertSessionHasNoErrors();
        $recovery = SiteRecovery::firstOrFail();
        $staging = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertFalse($staging->worker_claim_confirmed);
        $this->fakeWorkers($site->fresh());
        $this->complete($recovery);
        $this->assertTrue($staging->fresh()->worker_claim_confirmed);
        $this->assertSame('ready', $staging->fresh()->status);
        $this->assertDatabaseCount('site_backups', 1);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/restores')
            && ($request['create']['environment'] ?? null) === 'staging'
            && ($request['create']['source_site_slug'] ?? null) === 'example');
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite'])->assertSessionHasNoErrors();
        $overwrite = SiteRecovery::where('id', '!=', $recovery->id)->firstOrFail();
        $this->fakeWorkers($site->fresh());
        $this->complete($overwrite);
        $this->assertDatabaseCount('site_backups', 3);
        $this->assertNotNull($overwrite->fresh()->environments[0]['safety_backup_id']);
        $this->assertNull($overwrite->environments[0]['create']);
        $this->assertSame(2, $site->environments()->count());
    }

    /**
     * Restore and clone to an existing destination using that destination's worker.
     *
     * @return void
     */
    public function test_cross_worker_clone_and_restore_use_the_existing_destination_worker(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $staging = $site->environments()->create([
            'name' => 'staging', 'title' => 'Staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('staging'),
        ]);
        $this->fakeWorkers($site->fresh());
        $clone = app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging');
        $this->assertSame($worker->id, $clone->destination_worker_id);
        $this->complete($clone);
        $this->assertSame('ready', $clone->fresh()->state);
        $entry = $clone->fresh()->environments[0];
        $this->assertSame($site->rootEnvironment->worker_connection_id, SiteBackup::findOrFail($entry['backup_id'])->worker_connection_id);
        $this->assertSame($worker->id, SiteBackup::findOrFail($entry['safety_backup_id'])->worker_connection_id);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), $worker->url)
            && str_ends_with($request->url(), '/v1/sites/example-stage/restores')
            && ($request['external_source'] ?? null) === ['site_slug' => 'example', 'environment' => 'development']);
        $this->assertSame($worker->id, $staging->fresh()->worker_connection_id);
        $this->assertNull($staging->fresh()->worker_action_pending);

        $backup = $this->backup($site);
        $this->fakeWorkers($site->fresh());
        $restore = app(SiteRecoveries::class)->restore($site->fresh(), $backup, 'staging');
        $this->assertSame($worker->id, $restore->destination_worker_id);
        $this->complete($restore);
        $this->assertSame('ready', $restore->fresh()->state);
        $this->assertNotNull($restore->fresh()->environments[0]['safety_backup_id']);
    }

    /**
     * Create a standalone destination from the source snapshot on an assigned worker.
     *
     * @return void
     */
    public function test_clone_can_create_a_new_environment_on_an_assigned_worker(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->fakeWorkers($site);
        $clone = app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging', $worker->id);
        $staging = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertSame($worker->id, $staging->worker_connection_id);
        $this->assertFalse($staging->worker_claim_confirmed);
        $this->assertSame('recovery:'.$clone->id, $staging->worker_action_pending);
        $this->assertArrayNotHasKey('source_site_slug', $clone->environments[0]['create']);
        $this->fakeWorkers($site->fresh());
        $this->complete($clone);
        $this->assertSame('ready', $clone->fresh()->state);
        $this->assertTrue($staging->fresh()->worker_claim_confirmed);
        $this->assertNull($staging->fresh()->worker_action_pending);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), $worker->url)
            && str_ends_with($request->url(), '/restores')
            && ($request['external_source'] ?? null) === ['site_slug' => 'example', 'environment' => 'development']
            && ! isset($request['create']['source_site_slug']));
    }

    /**
     * A new clone uses an explicitly selected size and cannot exceed its worker cap.
     *
     * @return void
     */
    public function test_new_clone_reserves_selected_hosting_size_on_a_policy_worker(): void
    {
        [$site] = $this->site(true);
        $worker = $this->destination();
        $size = EnvironmentSizes::options()['staging'][0];
        $capacity = $this->workerCapacity() + [
            'hosting_size_policy_supported' => true,
            'hosting_size_policy' => ['staging' => [
                $size['id'] => ['max_environments' => 1, 'resources' => $size['allocation']],
            ]],
            'hosting_size_slots_used' => ['staging' => [$size['id'] => 1]],
        ];
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/clone";
        $input = ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite',
            'worker_connection_id' => $worker->id];
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")
            ->assertOk()->assertSee('Hosting size for the new environment');
        $this->post($path, $input)->assertSessionHasErrors('resources');
        $this->post($path, $input + ['size' => 'missing'])->assertSessionHasErrors('size');
        $this->post($path, $input + ['size' => $size['id']])->assertSessionHasErrors('resources');
        $this->assertDatabaseCount('site_recoveries', 0);
        $this->assertNull($site->rootEnvironment->fresh()->worker_action_pending);
        $capacity['hosting_size_slots_used']['staging'][$size['id']] = 0;
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        session()->forget('errors');
        $this->post($path, $input + ['size' => $size['id']])->assertSessionHasNoErrors();
        $staging = $site->environments()->where('name', 'staging')->firstOrFail();
        $recovery = SiteRecovery::firstOrFail();
        $this->assertSame($size['id'], $staging->size_snapshot['id']);
        $this->assertSame($size['allocation'], $staging->resource_allocation);
        $this->assertSame($size['id'], $recovery->environments[0]['create']['size_id']);
        $this->assertSame($size['allocation'], $recovery->environments[0]['create']['resources']);
        $this->fakeWorkers($site->fresh(), destinationCapacity: $capacity);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertTrue($staging->fresh()->worker_claim_confirmed);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/restores')
            && ($request['create']['size_id'] ?? null) === $size['id']);
    }

    /**
     * Do not substitute newly changed source limits after destination preflight.
     *
     * @return void
     */
    public function test_new_clone_rejects_source_resource_changes_after_capacity_preflight(): void
    {
        [$site] = $this->site(true);
        $worker = $this->destination();
        $this->fakeWorkers($site, destinationCapacity: $this->workerCapacity(), onCapacity: function () use ($site): void {
            $source = $site->rootEnvironment->fresh();
            $allocation = $source->resource_allocation;
            $allocation['ssh']['memory_mb'] += 64;
            $source->update(['resource_allocation' => $allocation]);
        });
        try {
            app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging', $worker->id);
            $this->fail('A changed source allocation must be reviewed again.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('resources', $exception->errors());
        }
        $this->assertDatabaseCount('site_recoveries', 0);
        $this->assertSame(1, $site->environments()->count());
    }

    /**
     * A new remote clone can use a verified existing worker-local group.
     *
     * @return void
     */
    public function test_remote_clone_joins_an_existing_worker_group_without_another_site_slot(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'remote-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'http://localhost:18083', 'resource_allocation' => ResourceAllocations::defaults('staging')]);
        $capacity = array_replace($this->workerCapacity(), ['sites_reserved' => 15, 'sites_remaining' => 0]);
        $this->fakeWorkers($site->fresh(), destinationCapacity: $capacity);
        $clone = app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'production', $worker->id);
        $this->assertSame($stage->worker_site_slug, $clone->environments[0]['create']['source_site_slug']);
        $this->fakeWorkers($site->fresh(), destinationCapacity: $capacity);
        $this->complete($clone);
        $this->assertSame('ready', $clone->fresh()->state);
        $this->assertTrue($site->environments()->where('name', 'production')->firstOrFail()->worker_claim_confirmed);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/restores')
            && ($request['create']['source_site_slug'] ?? null) === $stage->worker_site_slug);
    }

    /**
     * Reject a remote group whose worker reports a different theme identity.
     *
     * @return void
     */
    public function test_remote_clone_rejects_a_mismatched_worker_group(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'remote-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'http://localhost:18083', 'resource_allocation' => ResourceAllocations::defaults('staging')]);
        $this->fakeWorkers($site->fresh(), wrongRemoteGroup: true);
        try {
            app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'production', $worker->id);
            $this->fail('A mismatched worker group must not be used.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('site_recoveries', 0);
        $this->assertSame(2, $site->environments()->count());
    }

    /**
     * A new remote environment must have enough resources.
     *
     * @return void
     */
    public function test_remote_clone_requires_available_environment_capacity(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $capacity = array_replace($this->workerCapacity(), ['remaining' => ['cpu_millis' => 0, 'memory_mb' => 0]]);
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        try {
            app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging', $worker->id);
            $this->fail('A new environment requires available resources.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('resources', $exception->errors());
        }
        $this->assertDatabaseCount('site_recoveries', 0);
        $this->assertSame(1, $site->environments()->count());
    }

    /**
     * Require an assigned worker for a new remote clone through the API.
     *
     * @return void
     */
    public function test_remote_clone_api_enforces_worker_scope_and_reserves_the_selected_worker(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $this->fakeWorkers($site);
        $this->withToken(ApiToken::issue('Organization', ['sites:write'], $site->organization_id)['secret']);
        $input = ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite',
            'worker_connection_id' => $worker->id, 'size_id' => 'basic'];
        $url = "/api/v1/sites/{$site->id}/clone";
        $this->postJson($url, $input)->assertNotFound();
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->postJson($url, $input)->assertAccepted();
        $staging = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertSame($worker->id, $staging->worker_connection_id);
        $this->assertSame('basic', $staging->size_snapshot['id']);
    }

    /**
     * The browser offers assigned workers and submits the selected new placement.
     *
     * @return void
     */
    public function test_remote_clone_web_offers_and_uses_assigned_workers(): void
    {
        [$site, $user] = $this->site(true);
        $worker = $this->worker('Destination');
        $this->worker('Unassigned');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->actingAs($user, 'web');
        $this->fakeWorkers($site);
        $url = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->get($url)->assertOk()->assertSee('Worker for a new environment')->assertSee('Destination')->assertDontSee('Unassigned');
        $this->post($url.'/clone', ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite',
            'worker_connection_id' => $worker->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($worker->id, $site->environments()->where('name', 'staging')->firstOrFail()->worker_connection_id);
    }

    /**
     * Offer an existing remote group when cloning its staging environment to production.
     *
     * @return void
     */
    public function test_remote_clone_web_offers_a_worker_already_hosting_the_source(): void
    {
        [$site, $user] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'remote-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'http://localhost:18083', 'resource_allocation' => ResourceAllocations::defaults('staging')]);
        $this->actingAs($user, 'web');
        $this->fakeWorkers($site->fresh());
        $url = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $response = $this->get($url)->assertOk();
        $this->assertMatchesRegularExpression('/<option value="'.$worker->id.'"[^>]*>Destination<\\/option>/', $response->getContent());
        $this->assertMatchesRegularExpression('/<option value="'.$site->rootEnvironment->worker_connection_id.'"\\s+selected>[^<]*Source<\\/option>/', $response->getContent());
        $this->post($url.'/clone', ['source' => 'staging', 'destination' => 'production', 'confirmation' => 'overwrite',
            'worker_connection_id' => $worker->id])->assertRedirect()->assertSessionHasNoErrors();
        $production = $site->environments()->where('name', 'production')->firstOrFail();
        $this->assertSame($worker->id, $production->worker_connection_id);
        $clone = SiteRecovery::where('site_id', $site->id)->firstOrFail();
        $this->assertSame($stage->worker_site_slug, $clone->environments[0]['create']['source_site_slug']);
        $this->fakeWorkers($site->fresh());
        $this->complete($clone);
        $this->assertSame('ready', $clone->fresh()->state);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/restores')
            && ($request['create']['source_site_slug'] ?? null) === $stage->worker_site_slug
            && ($request['external_source']['site_slug'] ?? null) === $stage->worker_site_slug);
    }

    /**
     * Exclude unassigned workers, including an original worker whose assignment was removed.
     *
     * @return void
     */
    public function test_clone_worker_selector_only_offers_current_organization_assignments(): void
    {
        [$site, $user] = $this->site(true);
        $originalWorkerId = $site->rootEnvironment->worker_connection_id;
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->where('worker_connection_id', $originalWorkerId)->delete();
        $this->actingAs($user, 'web');
        $this->fakeWorkers($site);
        $url = "/organizations/{$site->organization_id}/sites/{$site->id}";

        $response = $this->get($url)->assertOk()->assertSee('Assign a worker to this organization');
        preg_match('/<select name="worker_connection_id" required[^>]*>(.*?)<\\/select>/s', $response->getContent(), $options);
        $this->assertNotEmpty($options);
        $this->assertStringNotContainsString('Source', $options[1]);
        $this->assertStringNotContainsString('Destination', $options[1]);
        $this->post($url.'/clone', ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite',
            'worker_connection_id' => $originalWorkerId])->assertNotFound();

        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $response = $this->get($url)->assertOk();
        preg_match('/<select name="worker_connection_id" required[^>]*>(.*?)<\\/select>/s', $response->getContent(), $options);
        $this->assertNotEmpty($options);
        $this->assertStringContainsString('Destination', $options[1]);
        $this->assertStringNotContainsString('Source', $options[1]);
        $this->assertMatchesRegularExpression('/<option value="" disabled\\s+selected>/', $options[1]);
    }

    /**
     * An explicit worker must not relocate an existing destination.
     *
     * @return void
     */
    public function test_clone_rejects_a_mismatched_worker_for_an_existing_destination(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $site->rootEnvironment->worker_connection_id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('staging')]);
        $this->fakeWorkers($site->fresh());
        $this->withToken(ApiToken::issue('Organization', ['sites:write'], $site->organization_id)['secret']);
        $this->postJson("/api/v1/sites/{$site->id}/clone", ['source' => 'development', 'destination' => 'staging',
            'confirmation' => 'overwrite', 'worker_connection_id' => $worker->id])->assertUnprocessable();
        $this->assertDatabaseCount('site_recoveries', 0);
        Http::assertNothingSent();
    }

    /**
     * Managed routing for a new remote destination uses its worker, not the source worker.
     *
     * @return void
     */
    public function test_remote_clone_publishes_managed_routing_on_destination_worker(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $routing = Mockery::mock(CloudflareRouting::class, [app(CloudflareApi::class)])->makePartial();
        $routing->shouldReceive('siteUrl')->once()->with('example', 'staging', $worker->id)->andReturn('https://stage.example.test');
        $routing->shouldReceive('ensureWorkerTunnel')->once()->with($worker->id);
        $routing->shouldReceive('publishSite')->once()->andReturnUsing(function ($environment) use ($worker): void {
            $this->assertSame($worker->id, $environment->worker_connection_id);
            $this->assertSame('https://stage.example.test', $environment->url);
        });
        $this->app->instance(CloudflareRouting::class, $routing);
        $this->fakeWorkers($site);
        $recovery = app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging', $worker->id);
        $this->fakeWorkers($site->fresh());
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
    }

    /**
     * Publish a recovered development SSH alias only after its placement is committed.
     *
     * @return void
     */
    public function test_recovery_provisions_development_ssh_after_committing_placement(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $access = Mockery::mock(CloudflareEditorAccess::class);
        $access->shouldReceive('provisionSSH')->once()->andReturnUsing(function ($environment) use ($destination): void {
            $persisted = $environment->fresh();
            $this->assertSame('development', $persisted->name);
            $this->assertNull($persisted->worker_action_pending);
            $this->assertTrue($persisted->worker_claim_confirmed);
            $this->assertSame($destination->id, $persisted->worker_connection_id);
        });
        $this->app->instance(CloudflareEditorAccess::class, $access);
        $this->fakeWorkers($site);

        $recovery = app(SiteRecoveries::class)->migrate($site, $destination->id);
        $this->complete($recovery);

        $this->assertSame('ready', $recovery->fresh()->state);
    }

    /**
     * Persist the destination's confirmed stopped state after migration.
     *
     * @return void
     */
    public function test_migration_preserves_a_stopped_environment_status(): void
    {
        [$site] = $this->site();
        $site->rootEnvironment->update(['status' => 'stopped']);
        $site = $site->fresh();
        $destination = $this->destination();
        $this->fakeWorkers($site);

        $recovery = app(SiteRecoveries::class)->migrate($site, $destination->id);
        $this->complete($recovery);

        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame('stopped', $site->rootEnvironment->fresh()->status);
        $this->assertSame($destination->id, $site->rootEnvironment->fresh()->worker_connection_id);
    }

    /**
     * An unconfirmed new placement remains fenced if its assignment is revoked.
     *
     * @param  bool  $grouped  Whether the destination worker already hosts a group.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_remote_clone_rechecks_new_destination_assignment(bool $grouped): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $assignment = $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        if ($grouped) {
            $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'remote-stage',
                'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
                'port' => 18083, 'url' => 'http://localhost:18083', 'resource_allocation' => ResourceAllocations::defaults('staging')]);
        }
        $this->fakeWorkers($site->fresh());
        $recovery = app(SiteRecoveries::class)->clone($site->fresh(), 'development', $grouped ? 'production' : 'staging', $worker->id);
        $assignment->delete();
        $this->fakeWorkers($site->fresh());
        try {
            app(SiteRecoveries::class)->reconcile($recovery);
            $this->fail('A revoked destination assignment must stop recovery.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('assigned to its organization', $exception->getMessage());
        }
        $this->assertTrue($site->environments()->get()->every(fn ($environment) => $environment->worker_action_pending === 'recovery:'.$recovery->id));
        Http::assertNothingSent();
    }

    /**
     * Inspection removes a missing new destination or retains an identified worker record.
     *
     * @param  bool  $created  Whether the worker created the destination before failing.
     * @param  bool  $grouped  Whether the destination worker already hosts a group.
     * @return void
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function test_remote_clone_release_inspects_unconfirmed_destination(bool $created, bool $grouped): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        if ($grouped) {
            $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'remote-stage',
                'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
                'port' => 18083, 'url' => 'http://localhost:18083', 'resource_allocation' => ResourceAllocations::defaults('staging')]);
        }
        $destinationName = $grouped ? 'production' : 'staging';
        $this->fakeWorkers($site->fresh());
        $recovery = app(SiteRecoveries::class)->clone($site->fresh(), 'development', $destinationName, $worker->id);
        $this->fakeWorkers($site->fresh(), failRestore: $created);
        if ($created) {
            $this->complete($recovery);
            $this->assertSame('failed', $recovery->fresh()->state);
        } else {
            $recovery->update(['state' => 'unknown']);
        }
        app(SiteRecoveries::class)->release($recovery->fresh());
        $this->assertSame('cancelled', $recovery->fresh()->state);
        $destination = $site->environments()->where('name', $destinationName)->first();
        if ($created) {
            $this->assertTrue($destination->worker_claim_confirmed);
            $this->assertNull($destination->worker_action_pending);
        } else {
            $this->assertNull($destination);
        }
        $this->assertNull($site->rootEnvironment->fresh()->worker_action_pending);
        if ($grouped) {
            $this->assertNull($site->environments()->where('name', 'staging')->firstOrFail()->worker_action_pending);
        }
    }

    /**
     * Inspection must not adopt a destination with unapproved resource limits.
     *
     * @return void
     */
    public function test_remote_clone_release_rejects_unexpected_destination_resources(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->fakeWorkers($site);
        $recovery = app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging', $worker->id);
        $this->fakeWorkers($site->fresh(), failRestore: true, wrongRestoredResources: true);
        $this->complete($recovery);
        try {
            app(SiteRecoveries::class)->release($recovery->fresh());
            $this->fail('A destination with unapproved limits must not be adopted.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertSame('failed', $recovery->fresh()->state);
        $this->assertFalse($site->environments()->where('name', 'staging')->firstOrFail()->worker_claim_confirmed);
        $this->assertTrue($site->environments()->get()->every(fn ($environment) => $environment->worker_action_pending === 'recovery:'.$recovery->id));
    }

    /**
     * Refuse recovery if a distributed member is unassigned.
     *
     * @return void
     */
    public function test_cross_worker_recovery_rejects_unassigned_placements(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->environments()->create([
            'name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
        ]);
        try {
            app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging');
            $this->fail('Unsafe distributed recovery was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('assigned to its organization', $exception->getMessage());
        }
        $this->assertDatabaseCount('site_recoveries', 0);
        Http::assertNothingSent();
    }

    /**
     * Keep reservations when a worker assignment is revoked before or during recovery.
     *
     * @param  bool  $duringUpload  Revoke after the destination receives the backup.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_cross_worker_recovery_rechecks_worker_assignments(bool $duringUpload): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $assignment = $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site->environments()->create([
            'name' => 'staging', 'title' => 'Staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('staging'),
        ]);
        $backup = $this->backup($site);
        $this->fakeWorkers($site->fresh());
        $recovery = app(SiteRecoveries::class)->restore($site->fresh(), $backup, 'staging');
        $this->fakeWorkers($site->fresh(), onUpload: $duringUpload ? fn () => $assignment->delete() : null);
        if (! $duringUpload) {
            $assignment->delete();
        }
        try {
            $this->complete($recovery);
            $this->fail('Recovery must stop when a placement is no longer assigned.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('assigned to its organization', $exception->getMessage());
        }
        $this->assertFalse($recovery->fresh()->environments[0]['uploaded']);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'recovery:'.$recovery->id));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/restores'));
        if (! $duringUpload) {
            Http::assertNothingSent();
        }
    }

    /**
     * Do not continue a clone after its approved source placement or guarantee changes.
     *
     * @param  string  $change  Placement invariant to change.
     * @return void
     */
    #[TestWith(['source'])]
    #[TestWith(['organization'])]
    #[TestWith(['journal'])]
    public function test_cross_worker_clone_rechecks_source_and_site_placement(string $change): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site->environments()->create([
            'name' => 'staging', 'title' => 'Staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('staging'),
        ]);
        $this->fakeWorkers($site->fresh());
        $recovery = app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging');
        if ($change === 'source') {
            $site->rootEnvironment->update(['worker_site_slug' => 'different-source']);
        } elseif ($change === 'guarantee') {
            $site->update(['reserve_all_environments' => true]);
        } elseif ($change === 'journal') {
            $routing = $recovery->routing;
            unset($routing['recovery_placement']);
            $recovery->update(['routing' => $routing]);
        } else {
            $organization = Organization::create(['slug' => 'other-org', 'name' => 'Other organization']);
            foreach ([$site->rootEnvironment->worker_connection_id, $worker->id] as $workerId) {
                $organization->workerAssignments()->create(['worker_connection_id' => $workerId]);
            }
            $site->forceFill(['organization_id' => $organization->id])->saveOrFail();
        }
        $this->fakeWorkers($site->fresh());
        $failure = null;
        try {
            app(SiteRecoveries::class)->reconcile($recovery);
        } catch (HttpException|RuntimeException $exception) {
            $failure = $exception;
        }
        $this->assertNotNull($failure, 'A changed distributed recovery placement must be rejected.');
        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertStringContainsString($change === 'guarantee' ? 'whole-site resource guarantee' : 'approved organization or environment placements changed',
            $failure->getMessage());
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'recovery:'.$recovery->id));
        Http::assertNothingSent();
    }

    /**
     * Older destination workers must fail before snapshots or restoration start.
     *
     * @return void
     */
    public function test_cross_worker_recovery_requires_destination_support_before_backups(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site->environments()->create([
            'name' => 'staging', 'title' => 'Staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('staging'),
        ]);
        $this->fakeWorkers($site->fresh());
        $recovery = app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging');
        $this->fakeWorkers($site->fresh(), externalRestoreSupported: false);
        try {
            app(SiteRecoveries::class)->reconcile($recovery);
            $this->fail('An incompatible destination worker was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertDatabaseCount('site_backups', 0);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertNotNull($site->rootEnvironment->fresh()->worker_action_pending);
    }

    /**
     * Do not upload a backup whose saved source identity changed after approval.
     *
     * @return void
     */
    public function test_cross_worker_restore_rechecks_saved_backup_source_before_upload(): void
    {
        [$site] = $this->site(true);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site->environments()->create([
            'name' => 'staging', 'title' => 'Staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('staging'),
        ]);
        $backup = $this->backup($site);
        $this->fakeWorkers($site->fresh());
        $recovery = app(SiteRecoveries::class)->restore($site->fresh(), $backup, 'staging');
        $backup->update(['worker_site_slug' => 'another-source']);
        try {
            $this->complete($recovery);
            $this->fail('A changed backup source was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertNotNull($site->rootEnvironment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    /**
     * Inspect the development worker's editor before reserving distributed recovery.
     *
     * @return void
     */
    public function test_cross_worker_recovery_rejects_an_open_remote_development_editor(): void
    {
        [$site] = $this->site(true);
        $site->rootEnvironment->update(['name' => 'production', 'resource_allocation' => ResourceAllocations::defaults('production')]);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site->environments()->create([
            'name' => 'development', 'title' => 'Development', 'worker_site_slug' => 'example-dev',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('development'),
        ]);
        $this->fakeWorkers($site->fresh(), themeEditorOpen: true);
        try {
            app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'production');
            $this->fail('Recovery was accepted while the remote editor was open.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('theme editing', strtolower($exception->getMessage()));
        }
        $this->assertDatabaseCount('site_recoveries', 0);
        Http::assertSent(fn ($request) => $request->url() === $worker->url.'/v1/sites/example-dev/theme-editor');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Keep all members fenced on failure and inspect each worker before release.
     *
     * @return void
     */
    public function test_failed_cross_worker_restore_inspects_both_workers_before_release(): void
    {
        [$site] = $this->site(true);
        $root = $site->rootEnvironment;
        $root->update(['name' => 'production', 'resource_allocation' => ResourceAllocations::defaults('production')]);
        $worker = $this->worker('Destination');
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $development = $site->environments()->create([
            'name' => 'development', 'title' => 'Development', 'worker_site_slug' => 'example-dev',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('development'),
        ]);
        $site = $site->fresh();
        $backup = $this->backup($site);
        $this->fakeWorkers($site);
        $recovery = app(SiteRecoveries::class)->restore($site, $backup, 'production');
        $this->assertSame($root->worker_connection_id, $recovery->destination_worker_id);
        Http::assertSent(fn ($request) => $request->url() === $worker->url.'/v1/worker');
        $this->fakeWorkers($site, true);
        $this->complete($recovery);
        $this->assertSame('failed', $recovery->fresh()->state);
        $this->assertNotNull($recovery->fresh()->environments[0]['safety_backup_id']);
        $this->assertNotNull($root->fresh()->worker_action_pending);
        $this->assertNotNull($development->fresh()->worker_action_pending);

        app(SiteRecoveries::class)->release($recovery->fresh());
        $this->assertSame('cancelled', $recovery->fresh()->state);
        $this->assertNull($root->fresh()->worker_action_pending);
        $this->assertNull($development->fresh()->worker_action_pending);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === $worker->url.'/v1/sites/example-dev');

        $this->fakeWorkers($site->fresh());
        $clone = app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'production');
        $this->complete($clone);
        $this->assertSame('ready', $clone->fresh()->state);
        $entry = $clone->fresh()->environments[0];
        $this->assertSame($worker->id, SiteBackup::findOrFail($entry['backup_id'])->worker_connection_id);
        $this->assertSame($root->worker_connection_id, SiteBackup::findOrFail($entry['safety_backup_id'])->worker_connection_id);
    }

    /**
     * Refuse unsupported slots, self-clones and concurrent provisioning reservations.
     *
     * @return void
     */
    public function test_clone_enforces_single_slots_and_collection_fences(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/clone";
        $this->post($path, ['source' => 'development', 'destination' => 'development', 'confirmation' => 'overwrite'])->assertSessionHasErrors('destination');
        $this->post($path, ['source' => 'development', 'destination' => 'extra', 'confirmation' => 'overwrite'])->assertSessionHasErrors('destination');
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite'])->assertSessionHasNoErrors();
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite'])->assertStatus(409);
        $this->assertSame(1, $site->environments()->where('name', 'staging')->count());
        $this->assertDatabaseCount('site_recoveries', 1);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$site->developmentEnvironment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertStatus(409);
        Http::assertSentCount(2);
    }

    /**
     * Complete a clone when the HTTP transport disposes its uploaded stream.
     *
     * @return void
     */
    public function test_clone_upload_handles_the_http_client_closing_the_file_stream(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $recovery = app(SiteRecoveries::class)->clone($site, 'development', 'staging');
        $this->fakeWorkers($site->fresh(), closeUpload: true);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertTrue($recovery->fresh()->environments[0]['uploaded']);
        $this->assertSame(['full backup bytes'], $this->uploads);
        $this->assertDatabaseCount('site_backups', 1);
    }

    public function test_stale_upload_cannot_advance_a_resumed_recovery_generation(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $recovery = app(SiteRecoveries::class)->clone($site, 'development', 'staging');
        $this->fakeWorkers($site->fresh(), onUpload: function () use ($recovery): void {
            $current = $recovery->fresh();
            $current->update(['state' => 'running', 'operation_generation' => $current->operation_generation + 1,
                'error' => 'Stopped for inspection']);
        });
        for ($i = 0; $i < 20; $i++) {
            try {
                app(SiteRecoveries::class)->reconcile($recovery->fresh());
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('stopped or released', $exception->getMessage());
                $current = $recovery->fresh();
                $this->assertSame('running', $current->state);
                $this->assertSame('Stopped for inspection', $current->error);
                $this->assertFalse($current->environments[0]['uploaded']);

                return;
            }
        }
        $this->fail('The stale upload did not encounter the pause fence.');
    }

    public function test_old_recovery_job_cannot_change_a_resumed_generation(): void
    {
        [$site] = $this->site();
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'clone',
            'destination_worker_id' => $site->developmentEnvironment->worker_connection_id,
            'state' => 'running', 'phase' => 'backing_up', 'environments' => [], 'routing' => [],
            'operation_generation' => 1, 'error' => 'Stopped for inspection']);
        $service = Mockery::mock(SiteRecoveries::class);
        $service->shouldNotReceive('reconcile');
        $job = new RunSiteRecovery($recovery->id, 0);
        $job->handle($service);
        $job->failed(new RuntimeException('old job failed'));
        $this->assertSame('running', $recovery->fresh()->state);
        $this->assertSame('Stopped for inspection', $recovery->fresh()->error);
    }

    /**
     * Distinguish routine in-flight work from operations requiring inspection.
     *
     * @param  bool  $organization  Whether to render an organization-owned site.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_site_operation_review_distinguishes_active_work_from_issues(bool $organization): void
    {
        [$site] = $this->site($organization);
        $path = $organization ? "/organizations/{$site->organization_id}/sites/{$site->id}" : "/organizations/{$site->organization_id}/sites/{$site->id}";
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'clone',
            'destination_worker_id' => $site->developmentEnvironment->worker_connection_id,
            'state' => 'running', 'phase' => 'backing_up', 'environments' => [], 'routing' => []]);
        $site->developmentEnvironment->update(['worker_action_pending' => 'recovery:'.$recovery->id]);
        $backup = $this->backup($site);
        $backup->update(['state' => 'transferring', 'phase' => 'transferring', 'error' => null,
            'reservation_action' => 'recovery:'.$recovery->id]);
        $sync = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);

        foreach (['queued', 'running'] as $state) {
            $recovery->update(['state' => $state, 'error' => null]);
            $site->developmentEnvironment->update(['worker_claim_confirmed' => false, 'status' => 'provisioning']);
            $page = $this->issuePage($this->get($path)->assertOk());
            $this->assertSame(0, $page->query('//tr[contains(@class, "site-issue")]')->length);
            $this->assertSame(0, $page->query('//*[@data-site-issues]//*[@id="site-issues-heading"]')->length);
            $this->assertSame(1, $page->query('//*[@data-site-jobs]//strong[normalize-space()="Cloning an environment"]')->length);
            $this->assertSame(1, $page->query('//*[@data-site-issues]//button[@type="button"][normalize-space()="Stop all site operations"]')->length);
            $this->assertSame(1, $page->query('//*[@id="backups"]//button[@aria-label="Cancel transfer"]')->length);
        }
        $backup->update(['state' => 'ready', 'worker_cleanup_pending' => true]);
        $this->assertSame(0, $this->issuePage($this->get($path))->query('//tr[contains(@class, "site-issue")]')->length);
        $backup->update(['state' => 'transferring', 'worker_cleanup_pending' => false]);
        foreach (['unknown', 'failed'] as $state) {
            $recovery->update(['state' => $state, 'error' => null]);
            $page = $this->issuePage($this->get($path)->assertOk());
            $this->assertSame(1, $page->query('//*[@data-site-issues]//*[@id="site-issues-heading"]')->length);
            $this->assertSame(1, $page->query('//tr[@data-issue="recovery-'.$recovery->id.'"][contains(., "Backup restore or site move needs attention")]//a[@href="#site-recovery-status"]')->length);
            $this->assertSame(1, $page->query('//*[@id="backups"]//button[@aria-label="Cancel transfer"]')->length);
        }
        $recovery->update(['state' => 'running', 'error' => 'Worker unavailable']);
        $this->assertSame(1, $this->issuePage($this->get($path))->query('//tr[@data-issue="recovery-'.$recovery->id.'"][contains(., "Worker unavailable")]')->length);
        $this->assertSame('recovery:'.$recovery->id, $site->developmentEnvironment->fresh()->worker_action_pending);
        $this->assertSame('queued', $sync->fresh()->state);
    }

    /**
     * Surface orphaned reservations and outstanding cleanup even without an error message.
     *
     * @return void
     */
    public function test_site_operation_review_shows_unconfirmed_reservations_and_cleanup(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_claim_confirmed' => false, 'status' => 'unknown']);
        $this->assertSame(1, $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk())
            ->query('//tr[@data-issue="environment-'.$environment->id.'-placement"]')->length);

        $environment->update(['status' => 'provisioning', 'worker_action_pending' => 'recovery:missing']);
        $this->assertSame(1, $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk())
            ->query('//tr[@data-issue="environment-'.$environment->id.'-placement"]')->length);

        $environment->update(['worker_claim_confirmed' => true, 'status' => 'ready', 'worker_action_pending' => 'recovery:missing']);
        $page = $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk());
        $this->assertSame(1, $page->query('//tr[@data-issue="environment-'.$environment->id.'-blocked"]//form[contains(@action, "/recover")]')->length);

        $environment->update(['worker_action_pending' => null]);
        $backup = $this->backup($site);
        $backup->update(['state' => 'ready', 'worker_cleanup_pending' => true, 'error' => 'Worker copy cleanup failed']);
        $this->assertSame(1, $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk())
            ->query('//tr[@data-issue="backup-'.$backup->id.'"][contains(., "Worker copy cleanup failed")]')->length);
    }

    /**
     * Treat a sync's retained safety backup as routine until the sync settles.
     *
     * @return void
     */
    public function test_site_activity_distinguishes_sync_backup_cleanup_from_attention(): void
    {
        [$site] = $this->site();
        $sync = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'staging', 'destination' => 'development',
            'state' => 'running', 'phase' => 'syncing']);
        $backup = $this->backup($site);
        $backup->update(['provenance' => 'sync', 'reservation_action' => 'sync:'.$sync->id,
            'state' => 'ready', 'phase' => 'complete', 'worker_cleanup_pending' => true]);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $issue = '//tr[@data-issue="backup-'.$backup->id.'"]';

        foreach (['queued', 'running'] as $state) {
            $sync->update(['state' => $state]);
            $this->assertSame(0, $this->issuePage($this->get($path)->assertOk())->query($issue)->length);
        }
        $backup->update(['error' => 'Backup cleanup failed']);
        $this->assertSame(1, $this->issuePage($this->get($path)->assertOk())->query($issue.'[contains(., "Backup cleanup failed")]')->length);
        $backup->update(['error' => null]);
        $sync->update(['state' => 'unknown']);
        $this->assertSame(1, $this->issuePage($this->get($path)->assertOk())->query('//tr[@data-issue="sync-'.$sync->id.'"]')->length);
        $sync->update(['state' => 'succeeded']);
        $this->assertSame(0, $this->issuePage($this->get($path)->assertOk())->query('//tr[contains(@class, "site-issue")]')->length);
    }

    /**
     * Keep routine syncs and backups neutral while surfacing uncertain transfers.
     *
     * @return void
     */
    public function test_site_operation_review_distinguishes_sync_and_backup_issues(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $rows = fn () => $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk())->query('//tr[contains(@class, "site-issue")]')->length;
        $sync = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'running']);
        $environment->update(['worker_action_pending' => 'sync:'.$sync->id]);
        $this->assertSame(0, $rows());
        $sync->update(['state' => 'unknown']);
        $this->assertSame(1, $rows());

        $sync->update(['state' => 'ready']);
        $environment->update(['worker_action_pending' => 'backup']);
        $backup = $this->backup($site);
        $backup->update(['state' => 'transferring', 'reservation_action' => 'backup']);
        $this->assertSame(0, $rows());
        $backup->update(['transfer_cancel_requested_at' => now()]);
        $this->assertSame(1, $rows());
    }

    public function test_release_rejects_unconfirmed_source_backup_or_portal_transfer(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'migration',
            'destination_worker_id' => $environment->worker_connection_id,
            'state' => 'unknown', 'phase' => 'backing_up', 'environments' => [], 'routing' => []]);
        $environment->update(['worker_action_pending' => 'recovery:'.$recovery->id]);
        $backup = $this->backup($site);
        $backup->update(['site_recovery_id' => $recovery->id, 'state' => 'transferring']);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/recoveries/{$recovery->id}/release";

        $this->post($path, ['confirmation' => 'release', 'inspected' => '1'])
            ->assertSessionHasErrors('recovery');
        Http::assertNothingSent();
        $this->assertSame('unknown', $recovery->fresh()->state);
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);

        $backup->update(['state' => 'ready']);
        Http::fake(fn () => Http::response(['operation_id' => $backup->id, 'site_slug' => $backup->worker_site_slug,
            'state' => 'running', 'phase' => 'exporting', 'size' => 0, 'error' => null]));
        $this->post($path, ['confirmation' => 'release', 'inspected' => '1'])
            ->assertSessionHasErrors('recovery');
        $this->assertSame('unknown', $recovery->fresh()->state);
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_contains($request->url(), '/backups/'));

        Http::fake(fn () => Http::response([], 404));
        $this->post($path, ['confirmation' => 'release', 'inspected' => '1'])
            ->assertSessionHasErrors('recovery');
        $this->assertSame('unknown', $recovery->fresh()->state);
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
    }

    public function test_cancelled_transfer_stops_download_and_remaining_migration_phases(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'migration',
            'destination_worker_id' => $environment->worker_connection_id,
            'state' => 'running', 'phase' => 'backing_up', 'environments' => [], 'routing' => []]);
        $environment->update(['worker_action_pending' => 'recovery:'.$recovery->id]);
        $backup = $this->backup($site);
        Storage::disk('local')->delete('site-backups/'.$backup->id.'.tar.gz');
        $backup->update(['site_recovery_id' => $recovery->id, 'reservation_action' => 'recovery:'.$recovery->id,
            'state' => 'queued', 'phase' => 'queued']);
        Http::fake(function ($request, $options) use ($site, $backup) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/backups')) {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => $backup->worker_site_slug,
                    'state' => 'succeeded', 'phase' => 'complete', 'size' => 17,
                    'sha256' => hash('sha256', 'full backup bytes'), 'error' => null]);
            }
            if (str_ends_with($request->url(), '/bundle')) {
                $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/backups/{$backup->id}/cancel-transfer", ['confirmation' => $site->slug])
                    ->assertRedirect()->assertSessionHasNoErrors();
                $options['progress'](17, 1, 0, 0);
            }

            return Http::response([], 404);
        });

        try {
            app(SiteBackups::class)->reconcile($backup);
            $this->fail('A paused recovery must not complete its backup transfer.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('paused', $exception->getMessage());
        }
        $this->assertSame('unknown', $recovery->fresh()->state);
        $this->assertSame('unknown', $backup->fresh()->state);
        $this->assertSame(1, $recovery->fresh()->operation_generation);
        $this->assertSame('unknown', app(SiteRecoveries::class)->reconcile($recovery)->state);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/restores'));
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        Storage::disk('local')->assertMissing('site-backups/'.$backup->id.'.tar.gz');
    }

    public function test_transfer_cancel_requires_super_admin_and_exact_slug_and_retains_fences(): void
    {
        [$site] = $this->site();
        $administrator = auth('web')->user();
        $environment = $site->developmentEnvironment;
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'migration',
            'destination_worker_id' => $environment->worker_connection_id,
            'state' => 'running', 'phase' => 'backing_up', 'environments' => [], 'routing' => []]);
        $environment->update(['worker_action_pending' => 'recovery:'.$recovery->id]);
        $backup = $this->backup($site);
        $backup->update(['site_recovery_id' => $recovery->id, 'reservation_action' => 'recovery:'.$recovery->id,
            'state' => 'transferring', 'phase' => 'transferring']);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/backups/{$backup->id}/cancel-transfer";

        $page = $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk());
        $this->assertSame(1, $page->query('//*[@id="backups"]//button[@aria-label="Cancel transfer"]')->length);
        $this->assertStringContainsString('does not stop the worker backup or site containers', $page->document->textContent);
        $this->post($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->assertSame('running', $recovery->fresh()->state);
        $this->actingAs(User::factory()->create(['role' => 'view_only']), 'web')
            ->post($path, ['confirmation' => $site->slug])->assertForbidden();
        $this->assertSame('transferring', $backup->fresh()->state);
        $this->actingAs($administrator, 'web')->post($path, ['confirmation' => $site->slug])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('unknown', $recovery->fresh()->state);
        $this->assertSame('unknown', $backup->fresh()->state);
        $this->assertNotNull($backup->fresh()->transfer_cancel_requested_at);
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        $page = $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk());
        $this->assertSame(0, $page->query('//*[@id="backups"]//button[@aria-label="Cancel transfer"]')->length);
        $this->assertSame(1, $page->query('//tr[@data-issue="backup-'.$backup->id.'"]')->length);
        app(SiteBackups::class)->reconcile($backup->fresh());
        Http::assertNothingSent();
    }

    public function test_hard_stop_fences_site_before_targeting_both_placements_and_reports_partial_failure(): void
    {
        [$site] = $this->site();
        $admin = auth('web')->user();
        $source = $site->developmentEnvironment;
        $destination = $this->destination();
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'migration',
            'destination_worker_id' => $destination->id, 'state' => 'running', 'phase' => 'backing_up',
            'environments' => [['worker_id' => $source->worker_connection_id, 'slug' => 'example']], 'routing' => []]);
        $source->update(['worker_action_pending' => 'recovery:'.$recovery->id]);
        $backup = $this->backup($site);
        $backup->update(['site_recovery_id' => $recovery->id, 'reservation_action' => 'recovery:'.$recovery->id,
            'state' => 'transferring', 'phase' => 'transferring']);
        $sync = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging',
            'state' => 'running', 'operation_generation' => 0]);
        $other = Site::create(['application' => 'meros', 'slug' => 'other', 'title' => 'Other']);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop";
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertSee('Stop all site operations')
            ->assertSee(Copy::text('pages.shared.issues.stop-all.body'));
        $this->post($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->actingAs(User::factory()->create(['role' => 'view_only']), 'web')
            ->post($path, ['confirmation' => 'example'])->assertForbidden();
        $this->actingAs($admin, 'web');
        Http::fake(function ($request) use ($site, $source, $recovery, $backup, $sync) {
            $this->assertNotNull($site->fresh()->emergency_stop_requested_at);
            $this->assertSame('recovery:'.$recovery->id, $source->fresh()->worker_action_pending);
            $this->assertSame('unknown', $recovery->fresh()->state);
            $this->assertSame(1, $recovery->fresh()->operation_generation);
            $this->assertSame('unknown', $sync->fresh()->state);
            $this->assertSame(1, $sync->fresh()->operation_generation);
            $this->assertSame('unknown', $backup->fresh()->state);
            $this->assertNotNull($backup->fresh()->transfer_cancel_requested_at);
            $this->assertSame('example', $request['confirmation']);

            return str_starts_with($request->url(), 'https://source.')
                ? Http::response(['stopped' => true, 'inspection_required' => true])
                : Http::response([], 404);
        });
        $locks = [
            Cache::lock('site-recovery:'.$recovery->id, 1100),
            Cache::lock('site-sync:'.$site->id, 1100),
            Cache::lock('site-backup:'.$backup->id, 1100),
        ];
        foreach ($locks as $lock) {
            $this->assertTrue($lock->get());
        }
        try {
            $this->post($path, ['confirmation' => 'example'])->assertRedirect()->assertSessionHasNoErrors();
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
        $results = $site->fresh()->emergency_stop_results;
        $this->assertSame(['confirmed', 'unconfirmed'], array_column($results, 'state'));
        $this->assertSame([$source->worker_connection_id, $destination->id], array_column($results, 'worker_id'));
        Http::assertSentCount(2);
        $page = $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk());
        $this->assertSame(1, $page->query('//tr[@data-issue="site-emergency"]//button[@aria-label="Check and release"]')->length);
        $this->assertStringContainsString('Unconfirmed', $page->query('//tr[@data-issue="site-emergency"]//details')->item(0)->textContent);
        $this->assertSame(0, $page->query('//button[@type="button"][normalize-space()="Stop all site operations"]')->length);
        $this->post($path, ['confirmation' => 'example'])->assertRedirect()->assertSessionHasErrors('emergency_stop');
        $this->postJson($path, ['confirmation' => 'example'])->assertStatus(409)->assertJsonValidationErrors('emergency_stop');
        $this->assertSame('recovery:'.$recovery->id, $source->fresh()->worker_action_pending);
        $this->assertNull($other->fresh()->emergency_stop_requested_at);
    }

    public function test_inflight_sync_cannot_clear_fences_after_hard_stop(): void
    {
        [$site] = $this->site();
        $root = $site->developmentEnvironment;
        $stage = $site->environments()->create(['name' => 'staging', 'title' => 'Stage', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $root->worker_connection_id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('staging')]);
        $members = $site->environments()->orderBy('id')->get();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging',
            'state' => 'running', 'phase' => 'synchronizing', 'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []],
            'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all(),
            'operation_generation' => 0]);
        foreach ($members as $member) {
            $member->update(['worker_action_pending' => 'sync:'.$run->id]);
        }
        Http::fake(function ($request) use ($site, $root, $stage, $run) {
            if (str_ends_with($request->url(), '/abort')) {
                return Http::response(['stopped' => true, 'inspection_required' => true]);
            }
            if (str_ends_with($request->url(), '/environment-sync')) {
                app(SiteEmergencyStop::class)->stop($site);

                return Http::response(['operation_id' => $run->id, 'state' => 'succeeded', 'error' => null]);
            }
            $member = str_ends_with($request->url(), '/example-stage') ? $stage : $root;

            return Http::response(['application' => 'meros', 'slug' => $member->worker_site_slug, 'title' => $member->title,
                'url' => $member->url, 'port' => $member->port, 'status' => 'ready', 'error' => null]);
        });
        try {
            app(SiteEnvironmentSync::class)->reconcile($run);
            $this->fail('A stopped sync must not commit its stale completion.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('unknown', $run->fresh()->state);
        $this->assertSame(1, $run->fresh()->operation_generation);
        foreach ($members as $member) {
            $this->assertSame('sync:'.$run->id, $member->fresh()->worker_action_pending);
        }
    }

    public function test_hard_stop_retains_an_idle_environment_fence_even_after_worker_confirmation(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake(['*/abort' => Http::response(['stopped' => true, 'inspection_required' => true])]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop", ['confirmation' => 'example'])->assertRedirect();
        $this->assertSame('emergency-stop', $environment->fresh()->worker_action_pending);
        $this->assertSame('confirmed', $site->fresh()->emergency_stop_results[0]['state']);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasErrors();
        $this->assertSame('emergency-stop', $environment->fresh()->worker_action_pending);
    }

    public function test_stop_status_and_retry_remain_reachable_without_releasing_fences(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'emergency-stop']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'unconfirmed',
            'message' => 'The worker did not confirm stopping.',
        ]]])->saveOrFail();
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop";
        $page = $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk());
        $this->assertSame(1, $page->query('//tr[@data-issue="site-emergency"]//button[@aria-label="Check and release"]')->length);
        $this->assertSame(1, $page->query('//tr[@data-issue="site-emergency"]//button[@aria-label="Check workers"]')->length);
        $this->assertSame(1, $page->query('//tr[@data-issue="site-emergency"]//button[@aria-label="Retry stop"]')->length);
        $this->assertSame(0, $page->query('//tr[@data-issue="environment-'.$environment->id.'-blocked"]')->length);
        Http::fake(['*' => Http::response([], 503)]);
        $this->post($path.'/check')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('unconfirmed', $site->fresh()->emergency_stop_results[0]['state']);
        $this->assertStringContainsString('could not be reached', $site->fresh()->emergency_stop_results[0]['observation']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*/abort' => Http::response(['stopped' => true, 'inspection_required' => true])]);
        $this->post($path.'/retry')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $site->fresh()->emergency_stop_results[0]['state']);
        $this->actingAs(User::factory()->create(['role' => 'view_only']), 'web');
        $this->post($path.'/check')->assertForbidden();
        $this->post($path.'/retry', ['confirmation' => 'example'])->assertForbidden();
        $this->post($path.'/release')->assertForbidden();
        $this->assertNotNull($site->fresh()->emergency_stop_requested_at);
        $this->assertSame('emergency-stop', $environment->fresh()->worker_action_pending);
    }

    public function test_emergency_controls_follow_all_operation_review_entries(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'emergency-stop']);
        $backup = $this->backup($site);
        $backup->update(['state' => 'unknown']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'unconfirmed',
            'message' => 'Inspection required.',
        ]]])->saveOrFail();
        $page = $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk());
        $this->assertSame(['site-emergency', 'backup-'.$backup->id], array_map(fn ($row) => $row->getAttribute('data-issue'),
            iterator_to_array($page->query('//tr[contains(@class, "site-issue")]'))));
        $this->assertSame(0, $page->query('//button[@type="button"][normalize-space()="Stop all site operations"]')->length);
        $site->forceFill(['emergency_stop_requested_at' => null, 'emergency_stop_results' => null])->saveOrFail();
        $page = $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk());
        $this->assertSame(0, $page->query('//tr[@data-issue="site-emergency"]')->length);
        $this->assertSame(1, $page->query('//*[@data-site-issues]//button[@type="button"][normalize-space()="Stop all site operations"]')->length);
    }

    public function test_emergency_placement_messages_and_links_render_as_list_items(): void
    {
        [$site] = $this->site();
        $workerId = $site->developmentEnvironment->worker_connection_id;
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [
            ['worker_id' => $workerId, 'slug' => 'example', 'state' => 'unconfirmed',
                'message' => 'Stop could not be confirmed.', 'observation' => 'Status could not be checked.'],
            ['worker_id' => $workerId, 'slug' => 'example-stage', 'state' => 'confirmed',
                'message' => 'Inspect this placement.'],
        ]])->saveOrFail();
        $detail = $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk())
            ->query('//tr[@data-issue="site-emergency"]//details[contains(@class, "site-issue-detail")]/p')->item(0);
        $this->assertSame(["Worker {$workerId} / example: Unconfirmed. Status could not be checked.",
            "Worker {$workerId} / example-stage: Confirmed. Inspect this placement."],
            array_values(array_filter(array_map('trim', explode("\n", $detail->textContent)))));
    }

    public function test_inspected_emergency_release_clears_only_the_emergency_fence(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'emergency-stop']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'confirmed',
            'message' => 'Inspection required.',
        ]]])->saveOrFail();
        $proof = ['generation' => str_repeat('a', 32), 'metadata' => str_repeat('b', 64), 'present' => true, 'status' => 'failed'];
        Http::fake(function ($request) use ($proof) {
            if ($request->method() === 'GET') {
                return Http::response($proof);
            }
            $this->assertSame('example', $request['confirmation']);
            $this->assertTrue($request['inspected']);
            $this->assertSame($proof, $request['proof']);

            return Http::response(['released' => true]);
        });
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop/release")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($site->fresh()->emergency_stop_requested_at);
        $this->assertNull($environment->fresh()->worker_action_pending);
        Http::assertSentCount(2);
    }

    /**
     * Check and release also settles a lifecycle action the stop interrupted once the worker proves it idle.
     *
     * @return void
     */
    public function test_check_and_release_settles_an_interrupted_start(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'start', 'status' => 'stopped']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'confirmed', 'message' => 'Stopped.',
        ]]])->saveOrFail();
        $proof = ['generation' => str_repeat('a', 32), 'metadata' => str_repeat('b', 64), 'present' => true, 'status' => 'failed'];
        Http::fake(function ($request) use ($proof, $environment) {
            if ($request->method() === 'POST') {
                return Http::response(['released' => true]);
            }

            return str_ends_with($request->url(), '/v1/sites/example')
                ? Http::response(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => $environment->port,
                    'url' => $environment->url, 'status' => 'stopped', 'error' => null])
                : Http::response($proof);
        });
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop/release")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($site->fresh()->emergency_stop_requested_at);
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertSame('stopped', $environment->fresh()->status);
    }

    /**
     * Refresh stop confirmation from worker proof without releasing reservations or sending mutations.
     *
     * @return void
     */
    public function test_stop_status_check_uses_worker_inspection_without_releasing_the_site(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'emergency-stop']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'unconfirmed', 'message' => 'Inspect.',
        ]]])->saveOrFail();
        Http::fake([
            '*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                'emergency_stop_supported' => true, 'emergency_release_supported' => true]),
            '*/abort' => Http::response(['generation' => str_repeat('a', 32), 'metadata' => str_repeat('b', 64), 'present' => true, 'status' => 'failed']),
        ]);
        $results = app(SiteEmergencyStop::class)->check($site);
        $this->assertSame('confirmed', $results[0]['state']);
        $this->assertSame('confirmed', $site->fresh()->emergency_stop_results[0]['state']);
        $this->assertNotNull($site->fresh()->emergency_stop_requested_at);
        $this->assertSame('emergency-stop', $environment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Only a current inspection may suppress a repeated stop request.
     *
     * @param  bool  $stillStopped  Whether current worker inspection confirms termination.
     * @return void
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_retry_stop_rechecks_historical_confirmation(bool $stillStopped): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'emergency-stop']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'confirmed',
            'message' => 'Previously stopped.',
        ]]])->saveOrFail();
        $stops = 0;
        Http::fake(function ($request) use ($stillStopped, &$stops) {
            if ($request->method() === 'GET') {
                return $stillStopped
                    ? Http::response(['generation' => str_repeat('a', 32), 'metadata' => str_repeat('b', 64), 'present' => true, 'status' => 'failed'])
                    : Http::response([], 409);
            }
            $this->assertSame('example', $request['confirmation']);
            $stops++;

            return Http::response(['stopped' => true, 'inspection_required' => true]);
        });
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop/retry", ['confirmation' => 'example'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame($stillStopped ? 0 : 1, $stops);
        $this->assertSame('confirmed', $site->fresh()->emergency_stop_results[0]['state']);
        $this->assertNotNull($site->fresh()->emergency_stop_requested_at);
        $this->assertSame('emergency-stop', $environment->fresh()->worker_action_pending);
    }

    /**
     * A failed fresh inspection must not leave the UI claiming a historical stop is current.
     *
     * @return void
     */
    public function test_stop_status_check_invalidates_stale_confirmation(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'emergency-stop']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'confirmed', 'message' => 'Previously stopped.',
        ]]])->saveOrFail();
        Http::fake([
            '*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                'emergency_stop_supported' => true, 'emergency_release_supported' => true]),
            '*/abort' => Http::response([], 409),
        ]);
        app(SiteEmergencyStop::class)->check($site);
        $this->assertSame('unconfirmed', $site->fresh()->emergency_stop_results[0]['state']);
        $this->assertNotNull($site->fresh()->emergency_stop_requested_at);
        $this->assertSame('emergency-stop', $environment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * An explicit inspected release cancels only a worker-confirmed unaccepted runtime UUID.
     *
     * @return void
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_emergency_release_requires_durable_worker_cancellation_of_unknown_runtime(bool $accepted): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $run = RuntimeUpgradeRun::create([
            'organization_id' => $site->organization_id, 'site_id' => $site->id, 'site_environment_id' => $environment->id,
            'worker_connection_id' => $environment->worker_connection_id, 'worker_site_slug' => 'example',
            'version' => 'v1.0.0', 'reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64),
            'previous_version' => 'v2.0.0', 'previous_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('b', 64),
            'placement' => [], 'state' => 'unknown', 'phase' => 'unconfirmed',
        ]);
        $environment->update(['worker_action_pending' => 'runtime:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForRuntimeUpgrade($run);
        $backup->update(['state' => 'unknown', 'transfer_cancel_requested_at' => now()]);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'unconfirmed', 'message' => 'Inspect.',
        ]]])->saveOrFail();
        $proof = ['generation' => str_repeat('a', 32), 'metadata' => str_repeat('b', 64), 'present' => true, 'status' => 'failed'];
        Http::fake(function ($request) use ($proof, $run, $accepted) {
            if ($request->method() === 'GET') {
                return Http::response($proof);
            }
            $this->assertSame([$run->id], $request['cancel_runtime_upgrades']);
            $this->assertSame($proof, $request['proof']);

            return $accepted ? Http::response(['released' => true]) : Http::response([], 409);
        });
        $response = $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop/release", ['confirmation' => 'example', 'inspected' => '1']);
        $response->assertRedirect();
        if ($accepted) {
            $response->assertSessionHasNoErrors();
            $this->assertSame('cancelled', $run->fresh()->state);
            $this->assertNull($environment->fresh()->worker_action_pending);
            $this->assertSame('stopped', $environment->fresh()->status);
            $this->assertNull($site->fresh()->emergency_stop_requested_at);
            $this->assertSame('failed', $backup->fresh()->state);
            $this->assertSame('not_started', $backup->fresh()->phase);
            $this->assertNull($backup->fresh()->transfer_cancel_requested_at);
        } else {
            $response->assertSessionHasErrors('emergency_stop');
            $this->assertSame('unknown', $run->fresh()->state);
            $this->assertSame('runtime:'.$run->id, $environment->fresh()->worker_action_pending);
            $this->assertNotNull($site->fresh()->emergency_stop_requested_at);
            $this->assertSame('unknown', $backup->fresh()->state);
        }
        Http::assertSentCount(2);
    }

    public function test_inspected_release_reports_partial_worker_failure_and_keeps_portal_fence(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $destination = $this->destination();
        $environment->update(['worker_action_pending' => 'emergency-stop']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [
            ['worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'unconfirmed', 'message' => 'Inspection required.'],
            ['worker_id' => $destination->id, 'slug' => 'example', 'state' => 'unconfirmed', 'message' => 'Inspection required.'],
        ]])->saveOrFail();
        $proof = ['generation' => str_repeat('a', 32), 'metadata' => str_repeat('b', 64), 'present' => true, 'status' => 'failed'];
        Http::fake(function ($request) use ($proof) {
            if ($request->method() === 'GET') {
                return Http::response($proof);
            }

            return str_starts_with($request->url(), 'https://source.')
                ? Http::response(['released' => true]) : Http::response([], 409);
        });
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop/release", ['confirmation' => 'example', 'inspected' => '1'])
            ->assertRedirect()->assertSessionHasErrors('emergency_stop');
        $this->assertNotNull($site->fresh()->emergency_stop_requested_at);
        $this->assertSame('emergency-stop', $environment->fresh()->worker_action_pending);
        $results = $site->fresh()->emergency_stop_results;
        $this->assertStringContainsString('released this environment', $results[0]['observation']);
        $this->assertStringContainsString('not confirmed', $results[1]['observation']);
    }

    public function test_release_requires_attestation_while_a_queue_process_may_still_run_the_transfer(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'backup']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'confirmed',
            'message' => 'Inspection required.',
        ]]])->saveOrFail();
        $backup = $this->backup($site);
        $backup->update(['state' => 'unknown', 'phase' => 'cancellation_requested', 'transfer_cancel_requested_at' => now()]);
        DB::table('operation_attempts')->insert(['operation_type' => 'backup', 'operation_id' => (string) $backup->id,
            'worker_id' => (string) Str::uuid(), 'started_at' => now()->subMinute()]);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop/release";
        $this->post($path)->assertRedirect()->assertSessionHasErrors('emergency_stop')->assertSessionHas('emergency_unproven', 1);
        $this->assertNotNull($site->fresh()->emergency_stop_requested_at);
        $page = $this->issuePage($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk());
        $this->assertSame(1, $page->query('//dialog[.//h3[normalize-space()="Release without proof"]]//input[@name="attested"]')->length);
        $this->assertSame(1, $page->query('//form[contains(@action, "/queue-workers/restart")]')->length);
        Http::assertNothingSent();

        $proof = ['generation' => str_repeat('a', 32), 'metadata' => str_repeat('b', 64), 'present' => true, 'status' => 'stopped'];
        Http::fake(fn ($request) => $request->method() === 'GET'
            ? Http::response(str_ends_with($request->url(), '/abort') ? $proof : ['status' => 'stopped', 'error' => null])
            : Http::response(['released' => true]));
        $this->post($path, ['attested' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($site->fresh()->emergency_stop_requested_at);
        $this->assertSame(['failed', 'stopped'], [$backup->fresh()->state, $backup->fresh()->phase]);
        $this->assertNull($backup->fresh()->transfer_cancel_requested_at);
        $this->assertSame(0, DB::table('operation_attempts')->whereNull('finished_at')->count());
    }

    public function test_release_pauses_interrupted_recovery_once_its_queue_process_is_proven_stopped(): void
    {
        [$site] = $this->site();
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'restore', 'environments' => [], 'routing' => []]);
        $recovery->update(['state' => 'unknown', 'phase' => 'restoring']);
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'emergency-stop']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => [[
            'worker_id' => $environment->worker_connection_id, 'slug' => 'example', 'state' => 'confirmed', 'message' => 'Stopped.',
        ]]])->saveOrFail();
        $worker = (string) Str::uuid();
        DB::table('queue_worker_heartbeats')->insert(['worker_id' => $worker, 'connection' => 'database', 'queue' => 'default',
            'host_signature' => 'elsewhere', 'pid' => 1, 'process_token' => 'token', 'last_seen_at' => now(), 'stopped_at' => now()]);
        DB::table('operation_attempts')->insert(['operation_type' => 'recovery', 'operation_id' => $recovery->id,
            'worker_id' => $worker, 'started_at' => now()->subMinute()]);
        $proof = ['generation' => str_repeat('a', 32), 'metadata' => str_repeat('b', 64), 'present' => true, 'status' => 'stopped'];
        Http::fake(fn ($request) => $request->method() === 'GET'
            ? Http::response(str_ends_with($request->url(), '/abort') ? $proof : ['status' => 'stopped', 'error' => null])
            : Http::response(['released' => true]));
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/emergency-stop/release")
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($site->fresh()->emergency_stop_requested_at);
        $this->assertSame('unknown', $recovery->fresh()->state);
        $this->assertStringContainsString('Resume it', $recovery->fresh()->error);
    }

    public function test_read_only_editor_status_remains_available_during_emergency_stop(): void
    {
        [$site] = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'emergency-stop']);
        $site->forceFill(['emergency_stop_requested_at' => now(), 'emergency_stop_results' => []])->saveOrFail();
        Http::fake(['*/theme-editor' => Http::response([
            'state' => 'stopped', 'theme_path' => '/var/www/html/public/wp-content/themes/example',
            'browser_available' => false, 'desktop_available' => false, 'ssh_host' => 'localhost',
            'error' => null, 'browser_unavailable_reason' => null, 'desktop_unavailable_reason' => null,
        ])]);
        $this->getJson("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/theme/status")
            ->assertOk()->assertJsonPath('state', 'stopped');
        $this->assertSame('emergency-stop', $environment->fresh()->worker_action_pending);
    }

    public function test_unexpected_recovery_error_appears_in_a_dismissible_banner_and_pauses_the_loader(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $recovery = app(SiteRecoveries::class)->clone($site, 'development', 'staging');
        $error = new \TypeError('private diagnostic path');
        $service = Mockery::mock(SiteRecoveries::class);
        $service->shouldReceive('reconcile')->once()->andThrow($error);
        try {
            (new RunSiteRecovery($recovery->id))->handle($service);
            $this->fail('The queue failure must propagate.');
        } catch (\TypeError $exception) {
            $this->assertSame($error, $exception);
        }
        $this->assertSame('queued', $recovery->fresh()->state);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('Retrying…')->assertDontSee('Something unexpected stopped this operation.');
        $this->travel(Problem::QUIET_SECONDS + 1)->seconds();
        $page = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk();
        $page->assertSee('Something needs attention')->assertSee('Dismiss notification')
            ->assertSee('Something unexpected stopped this operation.')->assertSee('TypeError')->assertDontSee('private diagnostic path')
            ->assertSee('Pause automatic retries')->assertDontSee('Site creation has not been confirmed')
            ->assertDontSee('Site recovery in progress');
        $this->assertLessThan(strpos($page->getContent(), 'class="site-record-header"'), strpos($page->getContent(), 'data-page-notices'));
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/recoveries/{$recovery->id}/pause")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('unknown', $recovery->fresh()->state);
        $this->assertSame('recovery:'.$recovery->id, $site->developmentEnvironment->fresh()->worker_action_pending);
        (new RunSiteRecovery($recovery->id))->handle($service);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertSee('Resume after inspection')->assertSee('Release after inspection');
        $site->forceFill(['emergency_stop_requested_at' => now()])->saveOrFail();
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertDontSee('Resume after inspection')
            ->assertDontSee('Release after inspection')->assertSee('Release the site-wide emergency stop above before resuming or releasing this operation.');
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    /**
     * Report backup retry failures once they outlast the quiet retry window.
     *
     * @return void
     */
    public function test_backup_retry_failure_is_reported_at_the_top_of_the_site_page(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
        $backup->update(['state' => 'queued']);
        $service = Mockery::mock(SiteBackups::class);
        $service->shouldReceive('reconcile')->once()->andThrow(new RuntimeException('Could not reach the backup worker.'));
        try {
            (new RunSiteBackup($backup->id))->handle($service);
            $this->fail('The queue failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Could not reach the backup worker.', $exception->getMessage());
        }
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertDontSee('Could not reach the backup worker.');
        $this->travel(Problem::QUIET_SECONDS + 1)->seconds();
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertSee('Dismiss notification')->assertSee('Could not reach the backup worker.');
        $this->assertSame('queued', $backup->fresh()->state);
    }

    /**
     * Report synchronization retry failures using the same site-wide notice.
     *
     * @return void
     */
    public function test_sync_retry_failure_is_reported_at_the_top_of_the_site_page(): void
    {
        [$site] = $this->site();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);
        $service = Mockery::mock(SiteEnvironmentSync::class);
        $service->shouldReceive('reconcile')->once()->andThrow(new RuntimeException('Could not reach the synchronization worker.'));
        try {
            (new RunSiteEnvironmentSync($run->id))->handle($service);
            $this->fail('The queue failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Could not reach the synchronization worker.', $exception->getMessage());
        }
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertDontSee('Could not reach the synchronization worker.');
        $this->travel(Problem::QUIET_SECONDS + 1)->seconds();
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertSee('Dismiss notification')->assertSee('Could not reach the synchronization worker.');
        $this->assertSame('queued', $run->fresh()->state);
    }

    /**
     * Keep worker diagnostics private while providing configured help contacts.
     *
     * @return void
     */

    /**
     * Reject archive corruption and prevent deletion while its bytes are in use.
     *
     * @return void
     */
    public function test_restore_checks_integrity_and_protects_its_input_backup(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $backup = $this->backup($site);
        Storage::disk('local')->put('site-backups/'.$backup->id.'.tar.gz', 'wrong bytes');
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/backups/{$backup->id}/restore";
        $this->post($path, ['destination' => 'development', 'confirmation' => 'overwrite'])->assertSessionHasErrors('recovery');
        $this->assertDatabaseCount('site_recoveries', 0);
        Storage::disk('local')->put('site-backups/'.$backup->id.'.tar.gz', 'full backup bytes');
        $this->post($path, ['destination' => 'development', 'confirmation' => 'overwrite'])->assertSessionHasNoErrors();
        $this->delete("/backups/{$backup->id}", ['confirmation' => 'delete'])->assertSessionHasErrors('backup');
        $this->assertModelExists($backup);
        Http::assertSentCount(1);
    }

    /**
     * Verify every environment moves together and retained sources are not re-adopted.
     *
     * @return void
     */
    public function test_portal_migrates_all_environments_and_keeps_source_snapshots_paused(): void
    {
        [$site] = $this->site();
        $root = $site->developmentEnvironment;
        foreach (['staging', 'production'] as $name) {
            $site->environments()->create(['name' => $name, 'title' => 'Example', 'worker_site_slug' => 'example-'.$name,
                'worker_connection_id' => $root->worker_connection_id, 'worker_claim_confirmed' => true,
                'status' => 'ready', 'url' => 'http://localhost:'.($root->port + ($name === 'staging' ? 1 : 2)),
                'port' => $root->port + ($name === 'staging' ? 1 : 2),
                'resource_allocation' => ResourceAllocations::defaults($name)]);
        }
        $destination = $this->destination();
        $this->fakeWorkers($site->fresh());
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/migrate", ['worker_connection_id' => $destination->id, 'confirmation' => 'move', 'downtime' => '1'])->assertSessionHasNoErrors();
        $recovery = SiteRecovery::firstOrFail();
        $this->assertCount(3, $recovery->environments);
        $this->fakeWorkers($site->fresh());
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame(3, $site->environments()->where('worker_connection_id', $destination->id)->whereNull('worker_action_pending')->count());
        $this->assertSame(3, SiteBackup::where('site_recovery_id', $recovery->id)->where('keep_stopped', true)->where('state', 'ready')->count());
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && preg_match('#/v1/sites/[^/]+$#', $request->url()));
        $this->assertSame($destination->id, $root->fresh()->worker_connection_id);
        $this->assertNotSame($root->port, $root->fresh()->port);
        $before = count(Http::recorded());
        app(SiteRecoveries::class)->reconcile($recovery->fresh());
        $this->assertSame($before, count(Http::recorded()));
    }

    /**
     * Require an exact address preview before replacing public addresses with localhost.
     *
     * @return void
     */
    public function test_migration_to_local_requires_an_approved_current_address_preview(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $root = $site->developmentEnvironment;
        $root->update(['url' => 'https://site.example.test']);
        $destination = $this->destination();
        $service = app(SiteRecoveries::class);
        $plan = $service->migrationPlan($site->fresh(), $destination->id);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/migrate";
        $data = ['worker_connection_id' => $destination->id, 'confirmation' => 'move', 'downtime' => '1'];
        $this->post($path, $data)->assertSessionHasErrors('address_changes');
        $this->post($path, $data + ['address_changes' => '1', 'address_plan' => str_repeat('0', 64)])->assertSessionHasErrors('address_changes');
        $this->assertDatabaseCount('site_recoveries', 0);
        $this->post($path, $data + ['address_changes' => '1', 'address_plan' => $plan['fingerprint']])->assertSessionHasNoErrors();
        $recovery = SiteRecovery::firstOrFail();
        $this->assertArrayNotHasKey('public_url', $recovery->environments[0]['create']);
        $this->fakeWorkers($site->fresh());
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertStringStartsWith('http://localhost:', $root->fresh()->url);
        $this->assertSame($destination->id, $root->fresh()->worker_connection_id);
        $this->assertTrue($recovery->fresh()->routing['local_cleanup_complete']);
        $this->assertDatabaseCount('site_address_claims', 0);
    }

    /**
     * Publish newly generated vanity routing only after every worker restore is confirmed.
     *
     * @return void
     */
    public function test_migration_to_cloudflare_restores_with_the_approved_vanity_address_and_retries_routing(): void
    {
        [$site] = $this->site();
        $root = $site->developmentEnvironment;
        $destination = $this->destination();
        $destination->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'credentials' => ['token' => 'test'],
            'settings' => ['connected' => true, 'domains_enabled' => true, 'zone_name' => 'example.com']]);
        $deployment = CloudflareDeployment::create(['worker_key' => 'worker:'.$destination->id,
            'worker_connection_id' => $destination->id, 'name' => 'Destination',
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32), 'state' => 'running',
            'tunnel_id' => '12345678-1234-1234-1234-123456789abc']);
        $routing = Mockery::mock(CloudflareRouting::class, [app(CloudflareApi::class)])->makePartial();
        $routing->shouldReceive('ensureWorkerTunnel')->once()->with($destination->id);
        $publications = 0;
        $routing->shouldReceive('publishSite')->twice()->andReturnUsing(function ($environment) use ($destination, $deployment, &$publications): void {
            $this->assertSame($destination->id, $environment->worker_connection_id);
            $this->assertSame('https://example-dev.example.com', $environment->url);
            $this->assertSame('ready', $environment->status);
            $route = $deployment->routes()->firstOrCreate(['hostname' => 'example-dev.example.com'],
                ['kind' => 'site', 'site_environment_id' => $environment->id, 'origin' => 'http://localhost:'.$environment->port]);
            if ($publications++ === 0) {
                throw new RuntimeException('Routing confirmation was interrupted.');
            }
            $route->update(['state' => 'configured']);
        });
        $this->app->instance(CloudflareRouting::class, $routing);
        $service = app(SiteRecoveries::class);
        $plan = $service->migrationPlan($site, $destination->id);
        $this->fakeWorkers($site);
        $recovery = $service->migrate($site, $destination->id, true, $plan['fingerprint']);
        $this->assertTrue($recovery->environments[0]['create']['managed_ingress']);
        $this->assertSame('example-dev.example.com', $recovery->environments[0]['create']['managed_ingress_hostname']);
        try {
            $this->complete($recovery);
            $this->fail('The interrupted routing must retain its reservation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Routing confirmation was interrupted.', $exception->getMessage());
        }
        $this->assertSame($root->worker_connection_id, $root->fresh()->worker_connection_id);
        $this->assertSame($root->url, $root->fresh()->url);
        $recovery->fresh()->update(['state' => 'unknown']);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/recoveries/{$recovery->id}/release",
            ['confirmation' => 'release', 'inspected' => '1'])->assertSessionHasErrors('recovery');
        $recovery->fresh()->update(['state' => 'running']);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame($destination->id, $root->fresh()->worker_connection_id);
        $this->assertSame('https://example-dev.example.com', $root->fresh()->url);
        $this->assertDatabaseHas('site_address_claims', ['site_environment_id' => $root->id, 'hostname' => 'example-dev.example.com']);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && preg_match('#/v1/sites/[^/]+$#', $request->url()));
    }

    /**
     * Verify migration cannot be triggered by customer users or unassigned managers.
     *
     * @return void
     */
    public function test_only_assigned_portal_operators_can_migrate_to_assigned_workers(): void
    {
        [$site, $user] = $this->site(true);
        $this->fakeWorkers($site);
        $destination = $this->worker('Destination');
        $data = ['worker_connection_id' => $destination->id, 'confirmation' => 'move', 'downtime' => '1'];
        $this->actingAs($user, 'web')->post("/user/organizations/{$site->organization_id}/sites/{$site->id}/migrate", $data)->assertNotFound();
        $manager = auth('web')->user();
        $this->actingAs($manager, 'web');
        $manager->update(['role' => PortalRole::OrganizationManager]);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/migrate";
        $this->post($path, $data)->assertNotFound();
        $manager->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        $this->post($path, $data)->assertNotFound();
        $site->organization->workerAssignments()->create(['worker_connection_id' => $destination->id]);
        $this->post($path, $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('site_recoveries', 1);
    }

    /**
     * Refuse an older worker before taking safety or paused source snapshots.
     *
     * @return void
     */
    public function test_old_destination_worker_is_rejected_before_any_backup(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        $recovery = app(SiteRecoveries::class)->restore($site, $backup, 'development');
        try {
            app(SiteRecoveries::class)->reconcile($recovery);
            $this->fail('Old workers must not start recovery.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Update the worker', $exception->getMessage());
        }
        $this->assertDatabaseCount('site_backups', 1);
        Http::assertSentCount(2);
        $this->assertSame('recovery:'.$recovery->id, $site->developmentEnvironment->fresh()->worker_action_pending);
    }

    /**
     * Ensure a partial worker failure never releases an overwrite reservation.
     *
     * @return void
     */
    public function test_worker_restore_failure_keeps_safety_backup_and_fences(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $recovery = app(SiteRecoveries::class)->restore($site, $this->backup($site), 'development');
        $this->fakeWorkers($site, true);
        $this->complete($recovery);
        $this->assertSame('failed', $recovery->fresh()->state);
        $this->assertNotNull($recovery->fresh()->environments[0]['safety_backup_id']);
        $this->assertNotNull($site->developmentEnvironment->fresh()->worker_action_pending);
        $this->assertSame(2, SiteBackup::where('state', 'ready')->count());
    }

    /**
     * Permit inspected failure release without replaying imports or losing safety backups.
     *
     * @return void
     */
    public function test_failed_restore_can_be_released_only_after_settled_worker_inspection(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $recovery = app(SiteRecoveries::class)->restore($site, $this->backup($site), 'development');
        $this->fakeWorkers($site, true);
        $this->complete($recovery);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/recoveries/{$recovery->id}/release";
        $this->post($path, ['confirmation' => 'release'])->assertSessionHasErrors('inspected');
        $before = count(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/restores')));
        $this->post($path, ['confirmation' => 'release', 'inspected' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $recovery->fresh()->state);
        $this->assertNull($site->developmentEnvironment->fresh()->worker_action_pending);
        $this->assertSame($before, count(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/restores'))));
        $safety = SiteBackup::findOrFail($recovery->fresh()->environments[0]['safety_backup_id']);
        app(SiteBackups::class)->delete($safety);
        $this->assertModelMissing($safety);
    }

    /**
     * Verify recovery modals expose only usable same-site destinations.
     *
     * @return void
     */
    public function test_site_recovery_actions_use_icons_and_explicit_overwrite_modals(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
        $page = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk();
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $this->assertTrue($document->loadHTML($page->getContent()));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//div[contains(@class, "environment-actions")]//button[@title="Clone environment"]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmRestore"]//form[@action="'.route('organizations.sites.backups.restore', [$site->organization_id, $site->id, $backup->id]).'"]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmRestore"]//option[@value="development" and contains(., "overwrite existing")]')->length);
        $this->assertSame(0, $xpath->query('//dialog[@x-ref="confirmRestore"]//option[@value="staging"]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmClone"]//option[@value="staging" and contains(., "create new")]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmClone"]//input[@name="confirmation" and @value="overwrite"]')->length);
        $page->assertSee('All destination files and its database will be replaced after a safety backup.')
            ->assertDontSee('Restoring backups is not available yet.');
    }

    /**
     * Prevent deletion or repointing of a destination while its site is still on the source.
     *
     * @return void
     */
    public function test_migration_reserves_destination_worker_connection_before_any_placement_change(): void
    {
        [$site] = $this->site();
        $this->fakeWorkers($site);
        $destination = $this->destination();
        app(SiteRecoveries::class)->migrate($site, $destination->id);
        $this->delete("/workers/{$destination->id}")->assertSessionHasErrors('worker');
        $this->put("/workers/{$destination->id}", ['name' => 'Destination', 'url' => 'https://another.example.test',
            'password' => str_repeat('z', 32)])->assertSessionHasErrors('url');
        $this->assertModelExists($destination);
        $this->assertSame('https://destination.example.test', $destination->fresh()->url);
        Http::assertSentCount(4);
    }

    /**
     * Confirm vanity DNS and custom ingress move together without touching unrelated routes.
     *
     * @return void
     */
    public function test_managed_routing_cutover_preserves_unrelated_entries_and_is_idempotent(): void
    {
        [$source, $target, $route, $custom, $snapshots, $ports] = $this->routing();
        $configs = [];
        $dns = [];
        $this->fakeRouting($source, $target, $route, $custom, $configs, $dns);
        $routing = app(CloudflareRouting::class);
        $routing->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
        $this->assertSame($target->id, $route->fresh()->cloudflare_deployment_id);
        $this->assertSame($target->id, $custom->fresh()->cloudflare_deployment_id);
        $this->assertSame('http://localhost:22000', $custom->fresh()->origin);
        $this->assertSame($target->tunnel_id.'.cfargotunnel.com', $dns['content']);
        $this->assertSame(['external.example.test'], array_values(array_filter(array_column($configs[$source->tunnel_id]['ingress'], 'hostname'))));
        $this->assertContains(['hostname' => 'unrelated.example.test', 'service' => 'http://localhost:19000'], $configs[$target->tunnel_id]['ingress']);
        $this->assertContains(['hostname' => $custom->hostname, 'service' => 'http://localhost:22000'], $configs[$target->tunnel_id]['ingress']);
        $routing->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/dns_records/')));
    }

    /**
     * Resume the same route cutover safely after a provider timeout and DB rollback.
     *
     * @return void
     */
    public function test_interrupted_routing_cutover_keeps_ownership_and_resumes_without_rewriting_dns(): void
    {
        [$source, $target, $route, $custom, $snapshots, $ports] = $this->routing();
        $configs = [];
        $dns = [];
        $this->fakeRouting($source, $target, $route, $custom, $configs, $dns, interrupt: true);
        try {
            app(CloudflareRouting::class)->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
            $this->fail('An interrupted cutover must be explicit.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('may have completed', $exception->getMessage());
        }
        $this->assertSame($source->id, $route->fresh()->cloudflare_deployment_id);
        $this->assertSame($target->tunnel_id.'.cfargotunnel.com', $dns['content']);
        app(CloudflareRouting::class)->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
        $this->assertSame($target->id, $route->fresh()->cloudflare_deployment_id);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/dns_records/')));
    }

    /**
     * Refuse foreign DNS ownership before writing either tunnel configuration.
     *
     * @return void
     */
    public function test_routing_cutover_rejects_foreign_dns_without_any_writes(): void
    {
        [$source, $target, $route, $custom, $snapshots, $ports] = $this->routing();
        $configs = [];
        $dns = [];
        $this->fakeRouting($source, $target, $route, $custom, $configs, $dns);
        $dns['comment'] = 'another-owner';
        try {
            app(CloudflareRouting::class)->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
            $this->fail('Foreign DNS must not be overwritten.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Aeris no longer manages this migration DNS record. It was not changed.', $exception->getMessage());
        }
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertSame($source->id, $route->fresh()->cloudflare_deployment_id);
    }

    /**
     * Build portal-owned vanity and custom routes for a complete site move.
     *
     * @return array Routing fixtures and immutable ownership snapshots.
     */
    private function routing(): array
    {
        [$site] = $this->site();
        $destination = $this->destination();
        config(['aeris.cloudflare_provisioning_enabled' => true, 'services.cloudflare.token' => 'test-read-token',
            'services.cloudflare.write_token' => 'test-write-token', 'services.cloudflare.instance_id' => 'test']);
        $deployments = [];
        foreach ([$site->developmentEnvironment->worker_connection_id, $destination->id] as $index => $workerId) {
            $deployments[] = CloudflareDeployment::create(['worker_connection_id' => $workerId, 'worker_key' => 'worker:'.$workerId,
                'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'name' => 'tunnel-'.$workerId,
                'tunnel_id' => ($index === 0 ? '11111111' : '22222222').'-1111-4111-8111-111111111111', 'state' => 'running']);
        }
        [$source, $target] = $deployments;
        $route = $source->routes()->create(['site_environment_id' => $site->developmentEnvironment->id,
            'hostname' => 'dev.example.test', 'kind' => 'site', 'origin' => 'http://localhost:18082',
            'dns_id' => str_repeat('c', 32), 'state' => 'configured']);
        $custom = $source->routes()->create(['site_environment_id' => $site->developmentEnvironment->id,
            'hostname' => 'custom.example.test', 'kind' => 'custom', 'origin' => 'http://localhost:18082', 'state' => 'configured']);
        $snapshots = collect([$route, $custom])->map(fn ($record) => $record->only(['id', 'site_environment_id', 'cloudflare_deployment_id',
            'kind', 'hostname', 'origin', 'origin_request', 'dns_id']))->all();

        return [$source, $target, $route, $custom, $snapshots, [$site->developmentEnvironment->id => 22000]];
    }

    /**
     * Simulate provider state persisting even if the local transaction rolls back.
     *
     * @param  CloudflareDeployment  $source  Old worker tunnel.
     * @param  CloudflareDeployment  $target  New worker tunnel.
     * @param  CloudflareRoute  $route  Owned vanity DNS.
     * @param  CloudflareRoute  $custom  Custom-hostname ingress.
     * @param  array  $configs  Mutable remote tunnel configurations.
     * @param  array  $dns  Mutable remote DNS record.
     * @param  bool  $interrupt  Fail once before removing source ingress.
     * @return void
     */
    private function fakeRouting(CloudflareDeployment $source, CloudflareDeployment $target, CloudflareRoute $route, CloudflareRoute $custom, array &$configs, array &$dns, bool $interrupt = false): void
    {
        $configs = [
            $source->tunnel_id => ['ingress' => [['hostname' => $route->hostname, 'service' => $route->origin],
                ['hostname' => $custom->hostname, 'service' => $custom->origin],
                ['hostname' => 'external.example.test', 'service' => 'http://localhost:17000'], ['service' => 'http_status:404']]],
            $target->tunnel_id => ['ingress' => [['hostname' => 'unrelated.example.test', 'service' => 'http://localhost:19000'], ['service' => 'http_status:404']]],
        ];
        $dns = ['id' => $route->dns_id, 'name' => $route->hostname, 'type' => 'CNAME', 'content' => $source->tunnel_id.'.cfargotunnel.com',
            'proxied' => true, 'ttl' => 1, 'comment' => 'aeris:test:route:'.$route->id];
        Http::fake(function ($request) use (&$configs, &$dns, &$interrupt, $source) {
            if (str_contains($request->url(), '/dns_records/')) {
                if ($request->method() === 'PUT') {
                    $dns = $request->data() + ['id' => $dns['id']];
                }

                return Http::response(['success' => true, 'result' => $dns]);
            }
            $id = basename(dirname($request->url()));
            if ($request->method() === 'PUT') {
                if ($interrupt && $id === $source->tunnel_id) {
                    $interrupt = false;
                    throw new ConnectionException('test timeout');
                }
                $configs[$id] = $request['config'];
            }

            return Http::response(['success' => true, 'result' => ['config' => $configs[$id]]]);
        });
    }

    /**
     * Keep production as the migration root even when development is added later.
     *
     * @return void
     */
    public function test_migration_creates_the_original_production_root_before_a_later_development_child(): void
    {
        [$site] = $this->site();
        $root = $site->rootEnvironment;
        $root->update(['name' => 'production', 'resource_allocation' => ResourceAllocations::defaults('production')]);
        $child = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example-dev',
            'worker_connection_id' => $root->worker_connection_id, 'worker_claim_confirmed' => true,
            'status' => 'ready', 'url' => 'http://localhost:18083', 'port' => 18083,
            'resource_allocation' => ResourceAllocations::defaults('development')]);
        $this->fakeWorkers($site->fresh());
        $destination = $this->destination();
        $recovery = app(SiteRecoveries::class)->migrate($site->fresh(), $destination->id);
        $this->assertSame([$root->id, $child->id], array_column($recovery->environments, 'environment_id'));
        $this->assertSame('production', $recovery->environments[0]['create']['environment']);
        $this->assertArrayNotHasKey('source_site_slug', $recovery->environments[0]['create']);
        $this->assertSame('example', $recovery->environments[1]['create']['source_site_slug']);
    }

    /**
     * Reserve a missing development slot under its actual production root.
     *
     * @return void
     */
    public function test_clone_can_reserve_development_under_a_production_root(): void
    {
        $this->fakeWorkerCapacity();
        [$site] = $this->site();
        $site->rootEnvironment->update(['name' => 'production', 'resource_allocation' => ResourceAllocations::defaults('production')]);
        $recovery = app(SiteRecoveries::class)->clone($site->fresh(), 'production', 'development');
        $this->assertSame('development', $recovery->environments[0]['name']);
        $this->assertSame('example', $recovery->environments[0]['create']['source_site_slug']);
        $this->assertStringContainsString('-dev-', $recovery->environments[0]['slug']);
    }

    /**
     * A plan-change move restores the site with the new plan's sizes and then applies its terms.
     *
     * @return void
     */
    public function test_plan_change_migration_applies_the_new_plan_sizes_when_the_move_finishes(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $old = PortalPlan::create(['applications' => ['meros'], 'name' => 'Old', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1000, 'environments' => []]);
        $new = PortalPlan::create(['applications' => ['meros'], 'name' => 'New', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 2000, 'environments' => []]);
        $size = collect(EnvironmentSizes::options()['development'])->firstWhere('id', 'standard');
        $terms = ['environments' => ['development' => $size], 'period' => 'monthly', 'price' => 2000];
        $order = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $site->organization_id, 'portal_plan_id' => $old->id, 'site_id' => $site->id,
            'slug' => 'example', 'title' => 'Example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => ['environments' => [], 'period' => 'monthly', 'price' => 1000], 'status' => 'ready']);
        $order->subscription->update(['payment_method' => 'complimentary']);
        $change = ServicePlanChange::create(['service_subscription_id' => $order->subscription->id, 'portal_site_request_id' => $order->id,
            'site_id' => $site->id, 'from_plan_id' => $old->id, 'to_plan_id' => $new->id, 'previous_terms' => $order->plan_snapshot,
            'terms' => $terms, 'method' => 'migration', 'state' => 'moving', 'requested_by' => 'operator']);
        $this->fakeWorkers($site);

        $preview = app(SiteRecoveries::class)->migrationResources($site, $destination->id, planTerms: $terms);
        $this->assertSame($size['allocation'], $preview['resource_plan']['development']);
        $recovery = app(SiteRecoveries::class)->migrateForPlanChange($site, $destination->id, $terms, $change->id);
        $change->update(['site_recovery_id' => $recovery->id, 'destination_worker_id' => $destination->id]);
        $this->assertSame($change->id, $recovery->routing['plan_change']['id']);
        $this->fakeWorkers($site->fresh());
        $this->complete($recovery);

        $this->assertSame('ready', $recovery->fresh()->state);
        $environment = $site->developmentEnvironment()->firstOrFail();
        $this->assertSame([$destination->id, 'standard'], [$environment->worker_connection_id, $environment->size_snapshot['id']]);
        $this->assertSame($size['allocation'], $environment->resource_allocation);
        $this->assertSame('complete', $change->fresh()->state);
        $this->assertSame([$new->id, 2000], [$order->fresh()->portal_plan_id, $order->fresh()->plan_snapshot['price']]);
    }

    /**
     * Carry a selected size through destination admission and restoration.
     *
     * @return void
     */
    public function test_migration_preserves_a_classified_hosting_size_on_a_compatible_worker(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $allocation = $site->rootEnvironment->resource_allocation;
        $site->rootEnvironment->update(['size_snapshot' => ['id' => 'basic', 'name' => 'Basic', 'allocation' => $allocation]]);
        $site = $site->fresh();
        $capacity = $this->workerCapacity() + ['hosting_size_policy_supported' => true,
            'hosting_size_policy' => ['development' => ['basic' => ['max_environments' => 1, 'resources' => $allocation]]],
            'hosting_size_slots_used' => ['development' => ['basic' => 0]]];
        $this->fakeWorkers($site, destinationCapacity: $capacity, sourceSizeId: 'basic');
        $preview = app(SiteRecoveries::class)->migrationResources($site, $destination->id);
        $this->assertSame('basic', $preview['hosting_size_ids']['development']);
        $recovery = app(SiteRecoveries::class)->migrate($site, $destination->id, resourcePlan: $preview['resource_plan']);
        $this->assertSame('basic', $recovery->environments[0]['create']['size_id']);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame('basic', $site->rootEnvironment->fresh()->size_snapshot['id']);
    }

    /**
     * Reserve all destination allocations before stopping the source and release after restoration.
     *
     * @return void
     */
    public function test_migration_uses_a_durable_destination_capacity_hold(): void
    {
        [$site] = $this->site();
        $site->rootEnvironment->update(['status' => 'stopped']);
        $site = $site->fresh();
        $destination = $this->destination();
        $this->fakeWorkers($site, holdsSupported: true);
        $service = app(SiteRecoveries::class);
        $preview = $service->migrationResources($site, $destination->id);
        $this->assertTrue($preview['hold_supported']);
        $this->assertSame('ready', $preview['reservation_states']['development']);
        $recovery = $service->migrate($site, $destination->id, resourcePlan: $preview['resource_plan']);
        $hold = $recovery->routing['capacity_hold'];
        $this->assertSame('planned', $hold['state']);
        $this->assertSame($hold['id'], $recovery->environments[0]['create']['resource_hold_id']);

        $service->reconcile($recovery);
        $this->assertSame('creating', $recovery->fresh()->routing['capacity_hold']['state']);
        $this->assertDatabaseCount('site_backups', 0);
        $service->reconcile($recovery);
        $this->assertSame('active', $recovery->fresh()->routing['capacity_hold']['state']);
        $this->assertDatabaseCount('site_backups', 0);
        $this->complete($recovery);

        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame('released', $recovery->fresh()->routing['capacity_hold']['state']);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/restores')
            && ($request['create']['resource_hold_id'] ?? null) === $hold['id']);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/resource-holds/'.$hold['id']));
    }

    /**
     * Reconcile a lost create response without changing the hold identity.
     *
     * @return void
     */
    public function test_migration_retries_an_ambiguous_capacity_hold_creation(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $fail = true;
        $this->fakeWorkers($site, holdsSupported: true, onHold: function ($request) use (&$fail): void {
            if ($fail && $request->method() === 'POST' && str_ends_with($request->url(), '/v1/resource-holds')) {
                $fail = false;
                throw new ConnectionException('Lost hold response');
            }
        });
        $service = app(SiteRecoveries::class);
        $recovery = $service->migrate($site, $destination->id);
        $service->reconcile($recovery);
        try {
            $service->reconcile($recovery);
            $this->fail('The lost response must remain uncertain.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('may have completed', $exception->getMessage());
        }
        $this->assertSame('creating', $recovery->fresh()->routing['capacity_hold']['state']);
        $service->reconcile($recovery);
        $this->assertSame('active', $recovery->fresh()->routing['capacity_hold']['state']);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
    }

    /**
     * Resume an inspected queued migration without skipping hold acquisition.
     *
     * @return void
     */
    public function test_resuming_before_hold_creation_still_reserves_before_source_backup(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $this->fakeWorkers($site, holdsSupported: true);
        $service = app(SiteRecoveries::class);
        $recovery = $service->migrate($site, $destination->id);
        $recovery->update(['error' => 'The worker could not be contacted.']);
        $service->pause($recovery);
        $this->assertSame('unknown', $recovery->fresh()->state);
        $recovery->fresh()->update(['state' => 'running', 'error' => null]);

        $service->reconcile($recovery);
        $this->assertSame('creating', $recovery->fresh()->routing['capacity_hold']['state']);
        $service->reconcile($recovery);
        $this->assertSame('active', $recovery->fresh()->routing['capacity_hold']['state']);
        $this->assertDatabaseCount('site_backups', 0);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
    }

    /**
     * Release an inspected reservation without changing the source placement.
     *
     * @return void
     */
    public function test_releasing_a_paused_migration_releases_its_hold(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $this->fakeWorkers($site, holdsSupported: true);
        $service = app(SiteRecoveries::class);
        $recovery = $service->migrate($site, $destination->id);
        $service->reconcile($recovery);
        $service->reconcile($recovery);
        $holdId = $recovery->fresh()->routing['capacity_hold']['id'];
        $recovery->fresh()->update(['error' => 'The operation requires inspection.']);
        $service->pause($recovery);
        $service->release($recovery->fresh());

        $this->assertSame('cancelled', $recovery->fresh()->state);
        $this->assertSame($site->rootEnvironment->worker_connection_id, $site->rootEnvironment->fresh()->worker_connection_id);
        $this->assertNull($site->rootEnvironment->fresh()->worker_action_pending);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/resource-holds/'.$holdId));
    }

    /**
     * Persist a renewal request before contacting the worker and replay it after a lost response.
     *
     * @return void
     */
    public function test_migration_replays_an_ambiguous_hold_renewal(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $fail = true;
        $this->fakeWorkers($site, holdsSupported: true, onHold: function ($request) use (&$fail): void {
            if ($fail && str_ends_with($request->url(), '/renew')) {
                $fail = false;
                throw new ConnectionException('Lost renewal response');
            }
        });
        $service = app(SiteRecoveries::class);
        $recovery = $service->migrate($site, $destination->id);
        $service->reconcile($recovery);
        $service->reconcile($recovery);
        $this->travel(35)->minutes();
        $service->reconcile($recovery);
        $pending = $recovery->fresh()->routing['capacity_hold']['renewal'];
        try {
            $service->reconcile($recovery);
            $this->fail('The lost renewal response must remain uncertain.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('may have completed', $exception->getMessage());
        }
        $this->assertSame($pending, $recovery->fresh()->routing['capacity_hold']['renewal']);
        $service->reconcile($recovery);
        $this->assertSame($pending, $recovery->fresh()->routing['capacity_hold']['confirmed']['expires_at']);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
    }

    /**
     * Never create a new hold after an ambiguous request has aged beyond the safe retry window.
     *
     * @return void
     */
    public function test_migration_fences_stale_hold_creation_before_source_mutation(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $this->fakeWorkers($site, holdsSupported: true);
        $service = app(SiteRecoveries::class);
        $recovery = $service->migrate($site, $destination->id);
        $service->reconcile($recovery);
        $this->travel(51)->minutes();
        try {
            $service->reconcile($recovery);
            $this->fail('An expired creation window must require inspection.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('outcome is uncertain', $exception->getMessage());
        }
        $this->assertDatabaseCount('site_backups', 0);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/resource-holds'));
    }

    /**
     * Do not continue a partially restored migration after its hold expires.
     *
     * @return void
     */
    public function test_migration_does_not_replace_an_expired_hold_after_a_partial_restore(): void
    {
        [$site] = $this->site();
        $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-staging',
            'worker_connection_id' => $site->rootEnvironment->worker_connection_id, 'worker_claim_confirmed' => true,
            'status' => 'ready', 'url' => 'http://localhost:18083', 'port' => 18083,
            'resource_allocation' => ResourceAllocations::defaults('staging')]);
        $site = $site->fresh();
        $destination = $this->destination();
        $this->fakeWorkers($site, holdsSupported: true);
        $service = app(SiteRecoveries::class);
        $recovery = $service->migrate($site, $destination->id);
        for ($step = 0; $step < 30 && $recovery->fresh()->environments[0]['result'] === null; $step++) {
            $service->reconcile($recovery);
        }
        $this->assertNotNull($recovery->fresh()->environments[0]['result']);
        $this->assertNull($recovery->fresh()->environments[1]['result']);
        $this->travel(61)->minutes();
        try {
            $service->reconcile($recovery);
            $this->fail('An expired hold must prevent further restores.');
        } catch (RuntimeException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame('active', $recovery->fresh()->routing['capacity_hold']['state']);
        $this->assertNull($recovery->fresh()->environments[1]['result']);
        $creates = Http::recorded(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/resource-holds'));
        $this->assertCount(1, $creates);
    }

    /**
     * Release retries are safe when the worker deleted the hold but the response was lost.
     *
     * @return void
     */
    public function test_migration_retries_an_ambiguous_capacity_hold_release(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $fail = true;
        $this->fakeWorkers($site, holdsSupported: true, onHold: function ($request) use (&$fail): void {
            if ($fail && $request->method() === 'DELETE') {
                $fail = false;
                throw new ConnectionException('Lost release response');
            }
        });
        $service = app(SiteRecoveries::class);
        $recovery = $service->migrate($site, $destination->id);
        try {
            $this->complete($recovery);
            $this->fail('A lost release response must remain uncertain.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('may have completed', $exception->getMessage());
        }
        $this->assertSame('active', $recovery->fresh()->routing['capacity_hold']['state']);
        $this->assertNotNull($recovery->fresh()->environments[0]['result']);
        $this->complete($recovery);
        $this->assertSame('released', $recovery->fresh()->routing['capacity_hold']['state']);
        $this->assertSame('ready', $recovery->fresh()->state);
    }

    /**
     * Do not substitute a different size identity with identical resources.
     *
     * @return void
     */
    public function test_migration_rejects_a_source_hosting_size_identity_mismatch(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $allocation = $site->rootEnvironment->resource_allocation;
        $site->rootEnvironment->update(['size_snapshot' => ['id' => 'basic', 'name' => 'Basic', 'allocation' => $allocation]]);
        $this->fakeWorkers($site->fresh(), sourceSizeId: 'standard');

        try {
            app(SiteRecoveries::class)->migrationResources($site->fresh(), $destination->id);
            $this->fail('A different source hosting size must require reconciliation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('hosting size differs', $exception->getMessage());
        }
        $this->assertDatabaseCount('site_recoveries', 0);
    }

    /**
     * Reject a migration preview when total or type slots are already full.
     *
     * @return void
     */
    public function test_migration_preview_checks_worker_environment_slots(): void
    {
        [$site] = $this->site();
        $site->rootEnvironment->update(['status' => 'stopped']);
        $site = $site->fresh();
        $destination = $this->destination();
        $limits = ['development' => 1, 'staging' => 0, 'production' => 0];
        foreach ([
            ['max_environments' => 1, 'environment_type_slots_used' => ['development' => 0, 'staging' => 0, 'production' => 1]],
            ['max_environments' => 2, 'environment_type_slots_used' => ['development' => 1, 'staging' => 0, 'production' => 0]],
        ] as $case) {
            $capacity = $this->workerCapacity() + $case + ['environment_limit_supported' => true,
                'environments_registered' => 1, 'environment_slots_used' => 1,
                'environment_type_limits_supported' => true, 'environment_type_limits' => $limits];
            $this->fakeWorkers($site, destinationCapacity: $capacity);
            $this->getJson(route('organizations.sites.migration-resources', [$site->organization_id, $site]).'?worker_connection_id='.$destination->id)
                ->assertUnprocessable()->assertJsonValidationErrors('resources');
        }
        $capacity = $this->workerCapacity() + ['environment_limit_supported' => true,
            'max_environments' => 2, 'environments_registered' => 1, 'environment_slots_used' => 1,
            'environment_type_limits_supported' => true, 'environment_type_limits' => $limits,
            'environment_type_slots_used' => ['development' => 0, 'staging' => 0, 'production' => 1]];
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        $this->getJson(route('organizations.sites.migration-resources', [$site->organization_id, $site]).'?worker_connection_id='.$destination->id)
            ->assertOk();
        $this->assertDatabaseCount('site_recoveries', 0);
    }

    /**
     * Include destination service overhead for running and sequentially restored environments.
     *
     * @return void
     */
    public function test_migration_preview_accounts_for_destination_environment_overhead(): void
    {
        [$site] = $this->site();
        $site->rootEnvironment->update(['status' => 'stopped']);
        foreach (['staging' => 'stopped', 'production' => 'ready'] as $name => $state) {
            $site->environments()->create(['name' => $name, 'worker_site_slug' => 'example-'.$name,
                'worker_connection_id' => $site->rootEnvironment->worker_connection_id, 'worker_claim_confirmed' => true,
                'status' => $state, 'url' => 'http://localhost:18083', 'port' => 18083,
                'resource_allocation' => ResourceAllocations::defaults($name)]);
        }
        $site = $site->fresh();
        $destination = $this->destination();
        $plan = ResourcePlans::forSite($site);
        $total = ResourcePlans::reservationTotal($plan, ['development' => 'stopped', 'staging' => 'stopped', 'production' => 'ready'], true);
        $capacity = array_replace($this->workerCapacity(), [
            'remaining' => ['cpu_millis' => $total['cpu_millis'] + 200, 'memory_mb' => $total['memory_mb'] + 128],
            'new_environment_overhead' => ['cpu_millis' => 100, 'memory_mb' => 64],
        ]);
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        $preview = app(SiteRecoveries::class)->migrationResources($site, $destination->id, $plan);
        $this->assertSame($total['cpu_millis'], $preview['status']['remaining']['cpu_millis']);
        $this->assertSame($total['memory_mb'], $preview['status']['remaining']['memory_mb']);
        $this->assertSame(['cpu_millis' => 200, 'memory_mb' => 128], $preview['placement_overhead']);

        $capacity['remaining']['cpu_millis']--;
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        try {
            app(SiteRecoveries::class)->migrationResources($site, $destination->id, $plan);
            $this->fail('A move must not exceed destination capacity after overhead.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('resources', $exception->errors());
        }
        $this->assertDatabaseCount('site_recoveries', 0);
    }

    /**
     * A renewable hold must budget the full allocations of all stopped environments.
     *
     * @return void
     */
    public function test_hold_backed_migration_preview_budgets_every_stopped_environment(): void
    {
        [$site] = $this->site();
        $site->rootEnvironment->update(['status' => 'stopped']);
        $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-staging',
            'worker_connection_id' => $site->rootEnvironment->worker_connection_id, 'worker_claim_confirmed' => true,
            'status' => 'stopped', 'url' => 'http://localhost:18083', 'port' => 18083,
            'resource_allocation' => ResourceAllocations::defaults('staging')]);
        $site = $site->fresh();
        $destination = $this->destination();
        $plan = ResourcePlans::forSite($site);
        $states = ['development' => 'ready', 'staging' => 'ready'];
        $total = ResourcePlans::reservationTotal($plan, $states, true);
        $capacity = array_replace($this->workerCapacity(), [
            'remaining' => ['cpu_millis' => $total['cpu_millis'] + 200, 'memory_mb' => $total['memory_mb'] + 128],
            'new_environment_overhead' => ['cpu_millis' => 100, 'memory_mb' => 64],
        ]);
        $this->fakeWorkers($site, destinationCapacity: $capacity, holdsSupported: true);
        $preview = app(SiteRecoveries::class)->migrationResources($site, $destination->id, $plan);
        $this->assertSame($states, $preview['reservation_states']);
        $this->assertSame($total, $preview['totals']);
        $this->assertSame(['cpu_millis' => 200, 'memory_mb' => 128], $preview['placement_overhead']);

        $capacity['remaining']['memory_mb']--;
        $this->fakeWorkers($site, destinationCapacity: $capacity, holdsSupported: true);
        try {
            app(SiteRecoveries::class)->migrationResources($site, $destination->id, $plan);
            $this->fail('The full held allocation must fit after worker overhead.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('resources', $exception->errors());
        }
    }

    /**
     * Require explicit approval and fund future slots before restoring the first environment.
     *
     * @return void
     */
    public function test_migration_resizing_requires_the_reviewed_resource_plan_and_keeps_source_limits(): void
    {
        [$site] = $this->site();
        $site->rootEnvironment->update(['size_snapshot' => ['id' => 'basic', 'name' => 'Basic',
            'allocation' => $site->rootEnvironment->resource_allocation]]);
        $site = $site->fresh();
        $destination = $this->destination();
        $capacity = array_replace($this->workerCapacity(), [
            'budget' => ['cpu_millis' => 2000, 'memory_mb' => 5120],
            'remaining' => ['cpu_millis' => 2000, 'memory_mb' => 5120],
        ]);
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        $preview = $this->getJson(route('organizations.sites.migration-resources', [$site->organization_id, $site]).'?worker_connection_id='.$destination->id)
            ->assertOk()->assertJsonPath('resources_changed', true)->json();
        $this->assertDatabaseCount('site_recoveries', 0);
        $input = ['worker_connection_id' => $destination->id, 'confirmation' => 'move', 'downtime' => '1',
            'resource_plan' => json_encode($preview['resource_plan'], JSON_THROW_ON_ERROR),
            'resource_fingerprint' => $preview['resource_fingerprint']];
        $this->post(route('organizations.sites.migrate', [$site->organization_id, $site]), $input)->assertSessionHasErrors('resource_changes');
        $this->assertDatabaseCount('site_recoveries', 0);
        $source = $site->rootEnvironment->resource_allocation;
        $this->post(route('organizations.sites.migrate', [$site->organization_id, $site]), $input + ['resource_changes' => '1'])->assertSessionHasNoErrors();
        $recovery = SiteRecovery::firstOrFail();
        $this->assertSame($source, $site->rootEnvironment->fresh()->resource_allocation);
        $this->assertSame($preview['resource_plan']['development'], $recovery->environments[0]['create']['resources']);
        $this->assertArrayNotHasKey('resource_plan', $recovery->environments[0]['create']);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame($preview['resource_plan'], $site->fresh()->resource_plan);
        $this->assertSame($preview['resource_plan']['development'], $site->rootEnvironment->fresh()->resource_allocation);
        $this->assertNull($site->rootEnvironment->fresh()->size_snapshot);
    }

    /**
     * Migrating a production-only site must not add or remove plan entitlements.
     *
     * @return void
     */
    public function test_migration_preview_preserves_a_production_only_plan(): void
    {
        [$site] = $this->site();
        $allocation = ResourceAllocations::defaults('production');
        $site->update(['resource_plan' => ['production' => $allocation]]);
        $site->rootEnvironment->update(['name' => 'production', 'resource_allocation' => $allocation]);
        $site = $site->fresh();
        $destination = $this->destination();
        $this->fakeWorkers($site);
        $url = route('organizations.sites.migration-resources', [$site->organization_id, $site]);
        $preview = $this->getJson($url.'?'.http_build_query(['worker_connection_id' => $destination->id]))
            ->assertOk()->json();
        $this->assertSame(['production'], array_keys($preview['resource_plan']));
        $this->assertSame(['production'], array_keys($preview['profiles']['standard']));

        $expanded = $preview['resource_plan'] + ['staging' => ResourceAllocations::defaults('staging')];
        $this->getJson($url.'?'.http_build_query(['worker_connection_id' => $destination->id,
            'resource_plan' => json_encode($expanded, JSON_THROW_ON_ERROR)]))
            ->assertUnprocessable()->assertJsonValidationErrors('resources');
    }

    /**
     * Permit explicitly reviewed small testing plans without weakening admission.
     *
     * @return void
     */
    public function test_automatic_fit_can_use_lower_allowances_and_still_requires_approval(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $capacity = array_replace($this->workerCapacity(), [
            'budget' => ['cpu_millis' => 1000, 'memory_mb' => 1536],
            'remaining' => ['cpu_millis' => 1000, 'memory_mb' => 1536],
        ]);
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        $url = route('organizations.sites.migration-resources', [$site->organization_id, $site]);
        $this->getJson($url.'?'.http_build_query(['worker_connection_id' => $destination->id]))->assertUnprocessable();
        $query = ['worker_connection_id' => $destination->id, 'fit' => '1'];
        $preview = $this->getJson($url.'?'.http_build_query($query))->assertOk()->assertJsonPath('resources_changed', true)->json();
        $plan = $preview['resource_plan'];
        $this->assertTrue(ResourcePlans::valid($plan));
        $this->assertLessThanOrEqual(1536, $preview['totals']['memory_mb']);
        $this->assertLessThanOrEqual(1000, $preview['totals']['cpu_millis']);
        $this->assertLessThan(512, $plan['development']['setup']['memory_mb']);
        $over = $plan;
        $over['development']['app']['memory_mb'] = 1536;
        $this->getJson($url.'?'.http_build_query(['worker_connection_id' => $destination->id, 'resource_plan' => json_encode($over)]))
            ->assertUnprocessable()->assertJsonValidationErrors('resources');
        $this->getJson($url.'?'.http_build_query(array_replace($query, ['fit' => 'invalid'])))
            ->assertUnprocessable()->assertJsonValidationErrors('fit');
        $this->getJson($url.'?'.http_build_query($query + ['resource_plan' => json_encode($plan)]))
            ->assertUnprocessable()->assertJsonValidationErrors('fit');
        $source = $site->rootEnvironment->resource_allocation;
        $input = ['worker_connection_id' => $destination->id, 'resource_plan' => json_encode($plan, JSON_THROW_ON_ERROR),
            'confirmation' => 'move', 'downtime' => '1', 'resource_fingerprint' => $preview['resource_fingerprint']];
        $this->post(route('organizations.sites.migrate', [$site->organization_id, $site]), $input)->assertSessionHasErrors('resource_changes');
        $this->assertDatabaseCount('site_recoveries', 0);
        $this->post(route('organizations.sites.migrate', [$site->organization_id, $site]), $input + ['resource_changes' => '1'])->assertSessionHasNoErrors();
        $recovery = SiteRecovery::firstOrFail();
        $this->assertSame($source, $site->rootEnvironment->fresh()->resource_allocation);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame($plan, $site->fresh()->resource_plan);
    }

    /**
     * Reject stale approval even if changed destination capacity would still fit.
     *
     * @return void
     */
    public function test_migration_capacity_changes_require_a_new_resource_preview(): void
    {
        [$site] = $this->site();
        $destination = $this->destination();
        $capacity = $this->workerCapacity();
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        $preview = $this->getJson(route('organizations.sites.migration-resources', [$site->organization_id, $site]).'?worker_connection_id='.$destination->id)->assertOk()->json();
        $capacity['remaining']['cpu_millis']--;
        $capacity['reserved']['cpu_millis']++;
        $this->fakeWorkers($site, destinationCapacity: $capacity);
        $this->post(route('organizations.sites.migrate', [$site->organization_id, $site]), [
            'worker_connection_id' => $destination->id, 'confirmation' => 'move', 'downtime' => '1',
            'resource_plan' => json_encode($preview['resource_plan'], JSON_THROW_ON_ERROR),
            'resource_fingerprint' => $preview['resource_fingerprint'], 'resource_changes' => '1',
        ])->assertSessionHasErrors('resource_changes');
        $this->assertDatabaseCount('site_recoveries', 0);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Do not commit placement if a destination ignores approved environment limits.
     *
     * @return void
     */
    public function test_migration_requires_the_destination_to_confirm_environment_resources(): void
    {
        [$site] = $this->site();
        $source = $site->rootEnvironment->worker_connection_id;
        $destination = $this->destination();
        $this->fakeWorkers($site, wrongRestoredResources: true);
        $recovery = app(SiteRecoveries::class)->migrate($site, $destination->id);
        try {
            $this->complete($recovery);
            $this->fail('The destination with unapproved resources was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The destination did not confirm the approved environment resource limits.', $exception->getMessage());
        }
        $this->assertNotSame('ready', $recovery->fresh()->state);
        $this->assertSame($source, $site->rootEnvironment->fresh()->worker_connection_id);
        $this->assertNotNull($site->rootEnvironment->fresh()->worker_action_pending);
    }

    /**
     * Create one confirmed organization collection, optionally with an operator.
     *
     * @param  bool  $operator  Whether to create a super-admin operator.
     * @return array{Site, User|null} Site and optional operator.
     */
    private function site(bool $operator = false): array
    {
        $worker = $this->worker('Source');
        $org = Organization::create(['slug' => 'example-org', 'name' => 'Example organization']);
        $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $org->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'resource_plan' => ResourcePlans::fromAllocation(ResourceAllocations::defaults('development'), 'development')]);
        $user = $operator ? User::factory()->create(['role' => 'super_admin']) : null;
        $site->environments()->create(['name' => 'development', 'title' => 'Example', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18082, 'url' => 'http://localhost:18082', 'status' => 'ready',
            'resource_allocation' => ResourceAllocations::defaults('development')]);

        return [$site->fresh(), $user];
    }

    /**
     * Provide managed addresses without contacting Cloudflare in remote-seed tests.
     *
     * @param  bool  $publishRoute  Whether to simulate a successful managed route publication.
     * @return void
     */
    private function mockManagedRouting(bool $publishRoute = true): void
    {
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->andReturnUsing(fn ($slug, $name) => "https://{$slug}-{$name}.example.test");
        $routing->shouldReceive('ensureWorkerTunnel')->zeroOrMoreTimes();
        $routing->shouldReceive('publishSite')->zeroOrMoreTimes()->andReturnUsing(function ($environment) use ($publishRoute): void {
            if (! $publishRoute) {
                return;
            }
            $deployment = CloudflareDeployment::firstOrCreate(
                ['worker_key' => 'worker:'.$environment->worker_connection_id],
                ['worker_connection_id' => $environment->worker_connection_id, 'account_id' => str_repeat('a', 32),
                    'zone_id' => str_repeat('b', 32), 'name' => 'test', 'state' => 'running']
            );
            $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
                'hostname' => parse_url($environment->url, PHP_URL_HOST), 'origin' => 'http://localhost:'.$environment->port,
                'dns_id' => str_repeat('c', 32), 'state' => 'configured']);
        });
        $this->app->instance(CloudflareRouting::class, $routing);
    }

    /**
     * Register a migration destination worker assigned to the site organization.
     *
     * @return WorkerConnection Assigned destination worker.
     */
    private function destination(): WorkerConnection
    {
        $worker = $this->worker('Destination');
        Organization::where('slug', 'example-org')->firstOrFail()->workerAssignments()->create(['worker_connection_id' => $worker->id]);

        return $worker;
    }

    /**
     * Register an isolated authenticated worker.
     *
     * @param  string  $name  Fixture identity.
     * @return WorkerConnection Registered worker.
     */
    private function worker(string $name): WorkerConnection
    {
        return WorkerConnection::create(['name' => $name, 'url' => 'https://'.strtolower($name).'.example.test', 'token' => str_repeat('w', 32)]);
    }

    /**
     * Store a checksum-matched private snapshot.
     *
     * @param  Site  $site  Source collection.
     * @return SiteBackup Completed inventory entry.
     */
    private function backup(Site $site): SiteBackup
    {
        $environment = $site->developmentEnvironment;
        $body = 'full backup bytes';
        $backup = SiteBackup::create(['site_id' => $site->id, 'organization_id' => $site->organization_id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $site->slug, 'environment' => $environment->name,
            'state' => 'ready', 'size' => strlen($body), 'sha256' => hash('sha256', $body)]);
        Storage::disk('local')->put('site-backups/'.$backup->id.'.tar.gz', $body);

        return $backup;
    }

    /**
     * Advance a bounded fake-worker workflow to completion or operator intervention.
     *
     * @param  SiteRecovery  $recovery  Durable operation.
     * @return void
     */
    private function complete(SiteRecovery $recovery): void
    {
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $current = app(SiteRecoveries::class)->reconcile($recovery);
            if (! in_array($current->state, ['queued', 'running'], true) || $current->phase === 'awaiting_routing') {
                return;
            }
        }
        $this->fail('Recovery did not settle within its bounded steps.');
    }

    /**
     * Simulate authenticated worker lifecycle and byte transfers without live mutations.
     *
     * @param  Site  $site  Source fixture.
     * @param  bool  $failRestore  Report an explicit restore failure.
     * @param  bool  $closeUpload  Reproduce the real transport disposing its request body.
     * @param  array<string, mixed>|null  $destinationCapacity  Override destination admission capacity.
     * @param  bool  $omitRestoredPlan  Simulate a destination that ignores full-site funding.
     * @param  bool  $externalRestoreSupported  Advertise explicit external source validation.
     * @param  bool  $themeEditorOpen  Simulate an active development editor.
     * @param  bool  $wrongRestoredResources  Return different limits for a created destination.
     * @param  string|null  $sourceSizeId  Hosting size reported by the source worker.
     * @return void
     */
    private function fakeWorkers(Site $site, bool $failRestore = false, bool $closeUpload = false, ?array $destinationCapacity = null, bool $omitRestoredPlan = false, ?\Closure $onUpload = null, bool $externalRestoreSupported = true, bool $themeEditorOpen = false, bool $wrongRestoredResources = false, bool $wrongRemoteGroup = false, ?\Closure $onCapacity = null, ?string $sourceSizeId = null, bool $holdsSupported = false, ?\Closure $onHold = null): void
    {
        $site->load('environments', 'rootEnvironment');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $states = [];
        foreach ($site->environments as $environment) {
            if ($environment->worker_claim_confirmed) {
                $key = $environment->workerConnection->url.'/v1/sites/'.$environment->worker_site_slug;
                $states[$key] = ['application' => 'meros', 'slug' => $environment->worker_site_slug, 'title' => 'Example', 'port' => $environment->port,
                    'url' => $environment->url, 'status' => $environment->status, 'error' => null, 'theme_slug' => $site->slug, 'environment' => $environment->name,
                    'resources' => $environment->resource_allocation, 'reserve_all_environments' => $site->reserve_all_environments];
                if ($sourceSizeId !== null) {
                    $states[$key]['size_id'] = $sourceSizeId;
                }
                if ($wrongRemoteGroup && $environment->worker_connection_id !== $site->rootEnvironment->worker_connection_id) {
                    $states[$key]['theme_slug'] = 'another-theme';
                }
                if ($environment->id === $site->rootEnvironment->id) {
                    $states[$key]['resource_plan'] = $site->resource_plan;
                } else {
                    $groupRoot = $site->environments->where('worker_connection_id', $environment->worker_connection_id)->sortBy('id')->first();
                    if ($groupRoot->id !== $environment->id) {
                        $states[$key]['source_site_slug'] = $groupRoot->worker_site_slug;
                    }
                }
            }
        }
        $holds = [];
        Http::fake(function ($request, $options) use (&$states, &$holds, $site, $failRestore, $closeUpload, $destinationCapacity, $omitRestoredPlan, $onUpload, $externalRestoreSupported, $themeEditorOpen, $wrongRestoredResources, $onCapacity, $holdsSupported, $onHold) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                if (str_starts_with($request->url(), 'https://destination.')) {
                    $onCapacity?->__invoke();
                }

                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'restores_supported' => true, 'external_restore_supported' => $externalRestoreSupported,
                    'backup_keep_stopped_supported' => true, 'theme_editor_supported' => $themeEditorOpen,
                    'restore_resource_holds_supported' => $holdsSupported, 'resource_hold_renewal_supported' => $holdsSupported,
                    'resources' => str_starts_with($request->url(), 'https://destination.') && $destinationCapacity !== null
                        ? $destinationCapacity : $this->workerCapacity()]);
            }
            if ($holdsSupported && str_contains($request->url(), '/v1/resource-holds')) {
                $id = $request['id'] ?? basename(str_ends_with($request->url(), '/renew') ? dirname($request->url()) : $request->url());
                if ($request->method() !== 'DELETE' && isset($holds[$id])
                    && now()->greaterThanOrEqualTo(CarbonImmutable::parse($holds[$id]['expires_at']))) {
                    return Http::response([], 409);
                }
                if ($request->method() === 'POST' && str_ends_with($request->url(), '/v1/resource-holds')) {
                    $holds[$id] ??= ['id' => $id, 'root_slug' => $request['root_slug'], 'environments' => $request['environments'],
                        'expires_at' => now()->utc()->addHour()->format('Y-m-d\TH:i:s\Z')];
                } elseif ($request->method() === 'POST') {
                    if (! isset($holds[$id]) || ! in_array($holds[$id]['expires_at'], [$request['expected_expires_at'], $request['expires_at']], true)) {
                        return Http::response([], 409);
                    }
                    $holds[$id]['expires_at'] = $request['expires_at'];
                } elseif ($request->method() === 'DELETE') {
                    unset($holds[$id]);
                    $onHold?->__invoke($request);

                    return Http::response('', 204);
                }
                $onHold?->__invoke($request);

                return isset($holds[$id]) ? Http::response($holds[$id]) : Http::response([], 404);
            }
            if ($themeEditorOpen && str_ends_with($request->url(), '/theme-editor')) {
                return Http::response(['state' => 'ready', 'theme_path' => '/var/www/html/public/wp-content/themes/example',
                    'browser_available' => true, 'desktop_available' => false, 'ssh_host' => 'worker.example.test',
                    'error' => null, 'browser_unavailable_reason' => null, 'desktop_unavailable_reason' => null]);
            }
            if (str_ends_with($request->url(), '/v1/sites')) {
                return Http::response([]);
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if ($request->method() === 'PUT') {
                $this->uploads[] = $request->body();
                $onUpload?->__invoke();
                $id = basename(dirname($request->url()));
                if ($closeUpload) {
                    $request->toPsrRequest()->getBody()->close();
                }

                return Http::response(['operation_id' => $id, 'size' => 17, 'sha256' => hash('sha256', 'full backup bytes')]);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/backups')) {
                $backup = SiteBackup::findOrFail($request['operation_id']);
                $key = substr($request->url(), 0, -strlen('/backups'));
                if ($backup->keep_stopped) {
                    $states[$key]['status'] = 'stopped';
                }

                return Http::response(['operation_id' => $backup->id, 'site_slug' => $backup->worker_site_slug,
                    'state' => 'succeeded', 'phase' => 'complete', 'size' => 17, 'sha256' => hash('sha256', 'full backup bytes'),
                    'keep_stopped' => $backup->keep_stopped, 'error' => null]);
            }
            if ($request->method() === 'GET' && preg_match('~/backups/[0-9a-f-]{36}$~', $request->url())) {
                $backup = SiteBackup::find(basename($request->url()));
                if (! $backup) {
                    return Http::response([], 404);
                }

                return Http::response(['operation_id' => $backup->id, 'site_slug' => $backup->worker_site_slug,
                    'state' => $backup->state === 'ready' ? 'deleted' : 'failed', 'phase' => 'complete', 'size' => 0, 'error' => null]);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/restores')) {
                $key = substr($request->url(), 0, -strlen('/restores'));
                $slug = basename($key);
                $create = $request->data()['create'] ?? null;
                if ($create !== null) {
                    $port = 22000 + count($states);
                    $states[$key] = ['application' => 'meros', 'slug' => $slug, 'title' => 'Restored', 'port' => $port,
                        'url' => $create['public_url'] ?? 'http://localhost:'.$port, 'status' => ! empty($create['restore_stopped']) ? 'stopped' : 'ready', 'error' => null,
                        'theme_slug' => $site->slug, 'environment' => $create['environment'], 'resources' => $create['resources'],
                        'reserve_all_environments' => $create['reserve_all_environments'] ?? $site->reserve_all_environments];
                    if (isset($create['resource_plan']) && ! $omitRestoredPlan) {
                        $states[$key]['resource_plan'] = $create['resource_plan'];
                    }
                    if (isset($create['source_site_slug'])) {
                        $states[$key]['source_site_slug'] = $create['source_site_slug'];
                    }
                    if (isset($create['size_id'])) {
                        $states[$key]['size_id'] = $create['size_id'];
                    }
                    if ($wrongRestoredResources) {
                        $states[$key]['resources']['app']['memory_mb'] += 64;
                    }
                }

                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => $slug,
                    'state' => $failRestore ? 'failed' : 'succeeded', 'phase' => $failRestore ? 'failed' : 'complete', 'error' => null]);
            }
            if (str_ends_with($request->url(), '/bundle')) {
                fwrite($options['sink'], 'full backup bytes');

                return Http::response('', 200);
            }

            return Http::response($states[$request->url()] ?? [], isset($states[$request->url()]) ? 200 : 404);
        });
    }

    /**
     * Parse a rendered site page for issue and action queries.
     *
     * @param  TestResponse  $response  Rendered site page.
     * @return \DOMXPath Query helper for the page.
     */
    private function issuePage(TestResponse $response): \DOMXPath
    {
        $page = new \DOMDocument;
        $page->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

        return new \DOMXPath($page);
    }
}
