<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Applications\Meros\Exceptions\ThemeEditingOpen;
use MM\Aeris\Applications\Meros\MerosApplication;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEditorAccess;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\DomainDns;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Jobs\ReconcileSiteEnvironment;
use MM\Aeris\Sites\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteAddressClaim;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Sites\Services\SiteEnvironmentSync;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\LegacyMessage;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class SiteEnvironmentsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'services.aeris_worker.token' => str_repeat('w', 32),
            'aeris.users_enabled' => true,
        ]);
        Http::preventStrayRequests();
        Queue::fake();
        WorkerConnection::create(['name' => 'Local', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('w', 32)]);
    }

    /**
     * Do not offer or provision an environment outside the site's saved plan.
     *
     * @return void
     */
    public function test_environment_creation_rejects_types_not_in_the_site_plan(): void
    {
        $site = $this->site();
        $site->update(['resource_plan' => ['development' => $site->resource_plan['development']]]);

        $this->get(route('organizations.sites.environments.create', [$site->organization_id, $site]))->assertStatus(409);
        $this->post(route('organizations.sites.environments.store', [$site->organization_id, $site]), [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.com',
            'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertSessionHasErrors('name');
        try {
            app(SiteRecoveries::class)->clone($site->fresh(), 'development', 'staging');
            $this->fail('A clone cannot create an unentitled environment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('destination', $exception->errors());
        }
        $this->assertDatabaseMissing('site_environments', ['site_id' => $site->id, 'name' => 'staging']);
        Http::assertNothingSent();
    }

    /**
     * WordPress-only actions are hidden and refused for an application that does not declare their capabilities.
     *
     * @return void
     */
    public function test_application_capabilities_gate_wordpress_operations(): void
    {
        $this->registerTestApplication('laravel');
        $site = $this->site('laravel');
        $environment = $site->developmentEnvironment;
        $base = "/organizations/{$site->organization_id}/sites/{$site->id}/environments";
        $unsupported = Copy::text('messages.sites.application-unsupported', ['application' => 'Laravel']);

        $this->get(route('organizations.sites.show', [$site->organization_id, $site->id]))->assertOk()
            ->assertSee('<span class="tag" title="Application">Laravel</span>', false)
            ->assertDontSee("$base/{$environment->id}/wordpress-administrators/create", false)
            ->assertSee("$base/{$environment->id}/backup", false)
            ->assertDontSee("$base/sync/run", false);
        $this->get("$base/{$environment->id}/wordpress-administrators/create")->assertStatus(422);
        $this->post("$base/{$environment->id}/wordpress-administrators", ['username' => 'admin', 'email' => 'admin@example.test',
            'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'])->assertStatus(422);
        $this->post("$base/{$environment->id}/information")->assertStatus(422);
        $this->getJson("$base/sync/tables/{$environment->id}")->assertStatus(422);
        $this->post(route('organizations.sites.environments.store', [$site->organization_id, $site]), [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertSessionHasErrors(['admin_user', 'admin_email', 'password']);
        try {
            app(SiteEnvironmentSync::class)->queue($site->fresh(), 'development', 'staging', ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []]);
            $this->fail('Unsupported operations must be refused.');
        } catch (HttpException $exception) {
            $this->assertSame([422, $unsupported], [$exception->getStatusCode(), $exception->getMessage()]);
        }
        $this->assertDatabaseCount('site_sync_runs', 0);
        Http::assertNothingSent();
    }

    /**
     * Route individual lifecycle and observation requests to the confirmed assigned worker.
     *
     * @return void
     */
    public function test_individual_operations_use_the_environment_worker_without_relaxing_group_guards(): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $site->forceFill(['organization_id' => $organization->id])->saveOrFail();
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $environment = $site->environments()->create([
            'name' => 'staging', 'worker_site_slug' => 'example-stage', 'worker_connection_id' => $worker->id,
            'worker_claim_confirmed' => true, 'status' => 'ready', 'port' => 18083, 'url' => 'https://stage.example',
        ]);
        $response = ['application' => 'meros', 'slug' => 'example-stage', 'title' => 'Example', 'port' => 18083,
            'url' => 'https://stage.example', 'status' => 'ready', 'error' => null];
        Http::fake([
            'https://remote.example/v1/sites/example-stage' => Http::response($response),
            'https://remote.example/v1/sites/example-stage/stop' => Http::response(array_replace($response, ['status' => 'stopped'])),
        ]);
        $operations = app(SiteEnvironmentOperations::class);
        $operations->refresh($environment->fresh());
        $this->postJson("/organizations/{$organization->id}/sites/{$site->id}/environments/{$environment->id}/lifecycle", ['action' => 'stop'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('stopped', $environment->fresh()->status);
        Http::assertSent(fn ($request) => $request->url() === $worker->url.'/v1/sites/example-stage/stop');
        try {
            $operations->workerFor($environment->fresh());
            $this->fail('Group operations must remain restricted to one worker.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    /**
     * Accept confirmed recovery actions without clearing uncertain-operation fences.
     *
     * @return void
     */
    public function test_failed_observation_allows_confirmed_lifecycle_results(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $url = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/lifecycle";
        $workerStatus = 'ready';
        Http::fake(function () use (&$workerStatus) {
            return Http::response(array_replace($this->workerSite(), ['status' => $workerStatus]));
        });
        foreach (['stop' => 'stopped', 'remove' => 'removed'] as $action => $status) {
            $environment->fresh()->update(['status' => 'failed']);
            $workerStatus = $status;
            $this->post($url, ['action' => $action])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($status, $environment->fresh()->status);
            $this->assertNull($environment->fresh()->worker_action_pending);
        }
        $environment->fresh()->update(['status' => 'failed']);
        $workerStatus = 'failed';
        $this->post($url, ['action' => 'stop'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('failed', $environment->fresh()->status);
        $workerStatus = 'ready';
        $this->post($url, ['action' => 'remove'])->assertSessionHasErrors('worker');
        $this->assertSame('failed', $environment->fresh()->status);
        $this->assertSame('remove', $environment->fresh()->worker_action_pending);
    }

    /**
     * Do not operate an unassigned placement.
     *
     * @return void
     */
    public function test_individual_operations_reject_unassigned_cross_worker_placements(): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $site->forceFill(['organization_id' => $organization->id])->saveOrFail();
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $environment = $site->environments()->create([
            'name' => 'staging', 'worker_site_slug' => 'example-stage', 'worker_connection_id' => $worker->id,
            'worker_claim_confirmed' => true, 'status' => 'ready', 'port' => 18083, 'url' => 'https://stage.example',
        ]);
        try {
            app(SiteEnvironmentOperations::class)->refresh($environment->fresh());
            $this->fail('Unsafe individual placement was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('assigned to its organization', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    /**
     * Resize only stopped environments against live capacity rather than old ceilings.
     *
     * @return void
     */
    public function test_resource_profiles_require_a_stopped_environment_and_can_resize_to_restart(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['resource_allocation' => ResourceAllocations::defaults('development')]);
        $allocation = ResourceAllocations::profiles('development')['lightweight'];
        $input = ['resource_disk_mb' => 0];
        foreach ($allocation as $service => $limits) {
            if ($service !== 'disk_mb') {
                foreach ($limits as $unit => $value) {
                    $input["resource_{$service}_{$unit}"] = $value;
                }
            }
        }
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/resources";
        foreach (['ready', 'removed'] as $status) {
            $environment->update(['status' => $status]);
            $this->putJson($path, $input)->assertConflict();
        }
        Http::assertNothingSent();
        $environment->update(['status' => 'stopped']);
        $workerLimits = $environment->resource_allocation;
        $workerPlan = $site->resource_plan;
        Http::fake([
            '*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $this->workerCapacity()]),
            '*/v1/sites/example' => function () use (&$workerLimits, &$workerPlan) {
                return Http::response(array_replace($this->workerSite(), [
                    'status' => 'stopped', 'environment' => 'development', 'resources' => $workerLimits,
                    'resource_plan' => $workerPlan, 'reserve_all_environments' => false,
                    'reserved_resources' => ['cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0],
                ]));
            },
            '*/resources' => function ($request) use (&$workerLimits, &$workerPlan) {
                $workerLimits = $request->data();
                $workerPlan['development'] = $workerLimits;

                return Http::response(array_replace($this->workerSite(), [
                    'status' => 'stopped', 'environment' => 'development', 'resources' => $workerLimits,
                    'resource_plan' => $workerPlan, 'reserve_all_environments' => false,
                ]));
            },
        ]);
        $this->putJson($path, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($allocation, $environment->fresh()->resource_allocation);
        $this->assertSame($allocation, $site->fresh()->resource_plan['development']);
        $input['resource_ssh_memory_mb'] = 1024;
        $this->putJson($path, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1024, $environment->fresh()->resource_allocation['ssh']['memory_mb']);
        $this->assertSame(1024, $site->fresh()->resource_plan['development']['ssh']['memory_mb']);
        Http::assertSentCount(6);
    }

    /**
     * A resize credits its current size but not a different, identical allocation.
     *
     * @return void
     */
    public function test_classified_resize_preserves_identity_and_enforces_target_slots(): void
    {
        $catalog = EnvironmentSizes::defaults();
        $catalog['development'][1] = array_replace($catalog['development'][0], ['id' => 'other', 'name' => 'Other']);
        $settings = PortalSetting::current();
        $settings->environment_sizes = $catalog;
        $settings->saveOrFail();
        $allocation = EnvironmentSizes::options()['development'][0]['allocation'];
        $this->assertSame('other', EnvironmentSizes::options()['development'][1]['id']);
        $this->assertEquals($allocation, EnvironmentSizes::options()['development'][1]['allocation']);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['status' => 'stopped', 'resource_allocation' => $allocation,
            'size_snapshot' => ['id' => 'basic', 'name' => 'Basic', 'allocation' => $allocation]]);
        $sizeId = 'basic';
        $used = ['basic' => 1, 'other' => 1];
        Http::fake(function ($request) use (&$sizeId, &$used, $allocation) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                $capacity = $this->workerCapacity() + [
                    'hosting_size_policy_supported' => true,
                    'hosting_size_policy' => ['development' => [
                        'basic' => ['max_environments' => 1, 'resources' => $allocation],
                        'other' => ['max_environments' => 1, 'resources' => $allocation],
                    ]],
                    'hosting_size_slots_used' => ['development' => $used],
                ];

                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity]);
            }
            if ($request->method() === 'PUT') {
                $this->assertStringEndsWith('/hosting-size', $request->url());
                $sizeId = $request->data()['size_id'];
            }

            return Http::response(array_replace($this->workerSite(), [
                'status' => 'stopped', 'environment' => 'development', 'size_id' => $sizeId,
                'resources' => array_reverse($allocation, true),
                'reserved_resources' => ['cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0],
            ]));
        });
        $input = ['size' => 'basic', 'resource_disk_mb' => $allocation['disk_mb']];
        foreach ($allocation as $service => $limits) {
            if ($service !== 'disk_mb') {
                foreach ($limits as $unit => $value) {
                    $input["resource_{$service}_{$unit}"] = $value;
                }
            }
        }
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/resources";
        $this->put($path, $input)->assertSessionHasNoErrors();
        $input['size'] = 'other';
        $this->put($path, $input)->assertSessionHasErrors('resources');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertSame('basic', $environment->fresh()->size_snapshot['id']);
        $used['other'] = 0;
        session()->forget('errors');
        $this->put($path, $input)->assertSessionHasNoErrors();
        $this->assertSame('other', $environment->fresh()->size_snapshot['id']);
        Http::assertSentCount(8);
    }

    /**
     * Managed DNS is charged in resize previews and saves, including retained production credit.
     *
     * @return void
     */
    public function test_resize_accounts_for_worker_service_overhead(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $allocation = ResourceAllocations::defaults('development');
        $environment->update(['status' => 'stopped', 'resource_allocation' => $allocation]);
        $overhead = ['cpu_millis' => 100, 'memory_mb' => 64];
        $remaining = ['cpu_millis' => 2750, 'memory_mb' => 6144];
        $name = 'development';
        $credit = ['cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0];
        Http::fake(function ($request) use (&$allocation, &$remaining, &$name, &$credit, $overhead) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                $capacity = $this->workerCapacity();
                $capacity['remaining'] = $remaining;

                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity]);
            }
            if ($request->method() === 'PUT') {
                $allocation = $request->data();
            }

            return Http::response(array_replace($this->workerSite(), [
                'status' => 'stopped', 'environment' => $name, 'resources' => $allocation,
                'resource_overhead' => $overhead,
                'reserved_resources' => $credit,
            ]));
        });
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/resources";
        $this->getJson($path.'/capacity')->assertOk()->assertJsonPath('overhead', $overhead)
            ->assertJsonPath('capacity.remaining.cpu_millis', 2750);
        $input = ['resource_disk_mb' => 0, 'resource_ssh_memory_mb' => 1024];
        $this->put($path, $input)->assertSessionHasErrors('resources');
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
        $remaining['cpu_millis'] = 2850;
        $remaining['memory_mb'] = 3647;
        $this->put($path, $input)->assertSessionHasErrors('resources');
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
        $remaining['memory_mb'] = 3648;
        $this->put($path, $input)->assertSessionHasNoErrors();
        $this->assertSame(1024, $environment->fresh()->resource_allocation['ssh']['memory_mb']);
        $this->assertSame(750, $environment->fresh()->resource_allocation['app']['cpu_millis']);
        $environment->update(['name' => 'production', 'resource_allocation' => ResourceAllocations::defaults('production')]);
        $name = 'production';
        $allocation = $environment->resource_allocation;
        $credit = ResourcePlans::total([$allocation]);
        $credit['cpu_millis'] += 100;
        $credit['memory_mb'] += 64;
        $this->getJson($path.'/capacity')->assertOk()->assertJsonPath('overhead', $overhead);
    }

    /**
     * Older or invalid overhead reports block resize before a worker mutation.
     *
     * @return void
     */
    public function test_resize_rejects_missing_or_invalid_worker_service_overhead(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $allocation = ResourceAllocations::defaults('development');
        $environment->update(['status' => 'stopped', 'resource_allocation' => $allocation]);
        $observed = [];
        Http::fake([
            '*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $this->workerCapacity()]),
            '*/v1/sites/example' => function () use (&$observed) {
                return Http::response($observed);
            },
        ]);
        foreach ([null, ['cpu_millis' => -1, 'memory_mb' => 64], ['cpu_millis' => 100]] as $overhead) {
            $observed = array_replace($this->workerSite(), [
                'status' => 'stopped', 'resources' => $allocation,
                'reserved_resources' => ['cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0],
            ]);
            if ($overhead === null) {
                unset($observed['resource_overhead']);
            } else {
                $observed['resource_overhead'] = $overhead;
            }
            $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/resources";
            $this->getJson($path.'/capacity')->assertStatus($overhead === null ? 422 : 409);
            $this->assertNull($environment->fresh()->worker_action_pending);
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    /**
     * Resize and inspect a remote environment using its assigned worker's capacity.
     *
     * @return void
     */
    public function test_remote_environment_resource_resize_and_recovery_use_its_worker(): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $assignment = $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'stopped',
            'port' => 18083, 'url' => 'https://stage.example', 'resource_allocation' => ResourceAllocations::defaults('staging')]);
        $limits = $stage->resource_allocation;
        $plan = $site->resource_plan;
        $siteResult = function () use ($stage, &$limits, &$plan) {
            return ['application' => 'meros', 'slug' => $stage->worker_site_slug, 'title' => 'Example', 'environment' => 'staging', 'status' => 'stopped',
                'port' => $stage->port, 'url' => $stage->url, 'error' => null, 'resources' => $limits,
                'resource_plan' => $plan, 'reserve_all_environments' => false,
                'resource_overhead' => ['cpu_millis' => 0, 'memory_mb' => 0],
                'reserved_resources' => ['cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0]];
        };
        Http::fake(function ($request) use (&$limits, &$plan, $siteResult) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $this->workerCapacity()]);
            }
            if ($request->method() === 'PUT') {
                $limits = $request->data();
                $plan['staging'] = $limits;
            }
            if (str_ends_with($request->url(), '/v1/sites')) {
                return Http::response([$siteResult()]);
            }

            return Http::response($siteResult());
        });
        $allocation = ResourceAllocations::profiles('staging')['lightweight'];
        $input = ['resource_disk_mb' => 0];
        foreach ($allocation as $service => $values) {
            if ($service !== 'disk_mb' && ! in_array($service, ['editor', 'test_db'], true)) {
                foreach ($values as $unit => $value) {
                    $input["resource_{$service}_{$unit}"] = $value;
                }
            }
        }
        $path = "/organizations/{$organization->id}/sites/{$site->id}/environments/{$stage->id}";
        $this->getJson($path.'/resources/capacity')->assertOk()->assertJsonStructure(['capacity', 'profiles']);
        $this->put($path.'/resources', $input)->assertSessionHasNoErrors();
        $this->assertSame($allocation, $stage->fresh()->resource_allocation);
        $this->assertSame($allocation, $site->fresh()->resource_plan['staging']);
        $stage->update(['worker_action_pending' => 'resources']);
        $this->post($path.'/recover', ['confirmation' => 'example-stage', 'inspected' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($stage->fresh()->worker_action_pending);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request->url() === 'https://remote.example/v1/sites/example-stage/resources');
        Http::assertSent(fn ($request) => $request->url() === 'https://remote.example/v1/sites');
        $assignment->delete();
        $this->getJson($path.'/resources/capacity')->assertConflict();
    }

    /**
     * New environment sizes use live capacity.
     *
     * @return void
     */
    public function test_new_environment_sizes_respect_live_capacity(): void
    {
        $site = $this->site();
        $capacity = $this->workerCapacity();
        $capacity['site_limit'] = 1;
        $capacity['sites_reserved'] = 1;
        $capacity['sites_remaining'] = 0;
        $capacity['remaining'] = ['cpu_millis' => 1100, 'memory_mb' => 1792];
        $capacity['size_presets'] = 'recommended';
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $url = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/create/capacity?name=staging";
        $plan = $this->getJson($url)->assertOk()->json('profiles.lightweight');
        $this->assertTrue(ResourceAllocations::valid($plan, 'staging'));
        $total = ResourcePlans::total([$plan]);
        $this->assertLessThanOrEqual(1100, $total['cpu_millis']);
        $this->assertLessThanOrEqual(1792, $total['memory_mb']);
        $response = $this->getJson($url)->assertOk();
        $this->assertSame(ResourceAllocations::profiles('staging')['expanded'], $response->json('profiles.expanded'));
        $response->assertJsonMissingPath('ceiling')->assertJsonMissingPath('capacity.sites_remaining');
        $this->getJson("/organizations/{$site->organization_id}/sites/{$site->id}/environments/create/capacity?name=development")->assertConflict();
    }

    /**
     * Scope new-environment capacity previews to authorized organization managers.
     *
     * @return void
     */
    public function test_organization_environment_size_preview_requires_an_assigned_manager(): void
    {
        [$site] = $this->organizationSite();
        $manager = User::create(['name' => 'Assigned', 'email' => 'assigned@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        $capacity = $this->workerCapacity();
        $capacity['site_limit'] = 1;
        $capacity['sites_reserved'] = 1;
        $capacity['sites_remaining'] = 0;
        $capacity['size_presets'] = 'recommended';
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/create/capacity?name=staging";
        $this->actingAs($manager, 'web')->getJson($path)->assertOk()->assertJsonStructure(['profiles' => ['lightweight']]);
        $manager->organizationAssignments()->delete();
        $this->getJson($path)->assertNotFound();
        $manager->update(['role' => PortalRole::ViewOnly]);
        $this->actingAs($manager->fresh(), 'web')->getJson($path)->assertForbidden();
        Http::assertSentCount(1);
    }

    /**
     * Save a newly confirmed hybrid environment's chosen size in the desired site plan.
     *
     * @return void
     */
    public function test_new_environment_updates_the_hybrid_desired_plan_with_its_confirmed_size(): void
    {
        $site = $this->site();
        $this->mockManagedRouting();
        $this->fakeWorkerCapacity();
        Http::fake(['*/v1/sites' => fn ($request) => Http::response([
            'application' => 'meros', 'slug' => $request['slug'], 'title' => 'Example', 'port' => 45679,
            'url' => $request['public_url'], 'status' => 'provisioning',
            'environment' => $request['environment'], 'resources' => $request['resources'],
        ], 202)]);
        $allocation = ResourceAllocations::profiles('staging')['lightweight'];
        $input = ['name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0];
        foreach ($allocation as $service => $limits) {
            if ($service !== 'disk_mb') {
                foreach ($limits as $unit => $value) {
                    if ($value > 0) {
                        $input["resource_{$service}_{$unit}"] = $value;
                    }
                }
            }
        }
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments", $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($allocation, $site->fresh()->resource_plan['staging']);
    }

    /**
     * Show sync controls and tabular history before backups.
     *
     * @return void
     */
    public function test_sync_history_is_a_table_above_backups_with_the_action_below_its_heading(): void
    {
        $site = $this->site();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging',
            'state' => 'succeeded', 'selection' => ['theme' => true, 'tables' => ['wp_options']], 'finished_at' => now()]);

        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSeeInOrder(['id="environment-sync"', '<h2>Environment sync', '>Sync environments</button>',
                'Sync history', 'Clear log', 'aria-label="Environment sync history"', 'id="sync-'.$run->id.'"',
                '<td>Development</td>', '<td>Staging</td>', 'Theme', '1 selected tables', 'Complete', '<h2>Backups'], false);
    }

    /**
     * Clear only confirmed terminal entries in the authorized site.
     *
     * @return void
     */
    public function test_clearing_sync_history_requires_confirmation_and_preserves_unresolved_runs_and_backups(): void
    {
        $site = $this->site();
        $backup = SiteBackup::create(['site_id' => $site->id, 'site_environment_id' => $site->developmentEnvironment->id,
            'worker_site_slug' => 'example-stage', 'site_slug' => 'example', 'environment' => 'staging', 'state' => 'ready']);
        $runs = collect(['succeeded', 'cancelled', 'queued', 'running', 'unknown', 'failed'])->mapWithKeys(fn ($state) => [
            $state => SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging',
                'state' => $state, 'safety_backup_id' => $backup->id]),
        ]);
        $site->developmentEnvironment->update(['worker_action_pending' => 'sync:'.$runs['failed']->id]);
        $other = Site::create(['application' => 'meros', 'title' => 'Other', 'slug' => 'other']);
        $foreign = SiteSyncRun::create(['site_id' => $other->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'succeeded']);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync/history";

        $this->delete($path)->assertSessionHasErrors('confirmation');
        $this->assertDatabaseCount('site_sync_runs', 7);
        $this->delete($path, ['confirmation' => 'clear'])->assertRedirect("/organizations/{$site->organization_id}/sites/{$site->id}#environment-sync")
            ->assertSessionHasNoErrors();
        foreach (['succeeded', 'cancelled'] as $state) {
            $this->assertModelMissing($runs[$state]);
        }
        foreach (['queued', 'running', 'unknown', 'failed'] as $state) {
            $this->assertModelExists($runs[$state]);
        }
        $this->assertModelExists($foreign);
        $this->assertModelExists($backup);
        $this->assertSame('sync:'.$runs['failed']->id, $site->developmentEnvironment->fresh()->worker_action_pending);
        Http::assertNothingSent();
    }

    /**
     * Apply organisation membership and role checks to history clearing.
     *
     * @return void
     */

    /**
     * Offer editing only in development without opening a service during page reads.
     *
     * @return void
     */
    public function test_theme_editor_page_is_development_only_and_does_not_start_editing_on_get(): void
    {
        $this->editorCloudflare();
        $site = $this->site();
        $stage = $this->stage($site);
        $environment = $site->developmentEnvironment;
        Http::fake(['*/theme-editor' => Http::response($this->themeEditorStatus()),
            '*/development-ssh' => Http::response($this->nativeSSHStatus())]);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('aria-label="Open in VS Code: Development"', false)
            ->assertDontSee('aria-label="Open in VS Code: Staging"', false);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$stage->id}/theme")->assertNotFound();
        $theme = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/theme")->assertOk()
            ->assertSee('Edit your development theme')->assertSee('Open browser editor')->assertDontSee('Enable SSH access')
            ->assertSee("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/ssh", false)
            ->assertDontSee('Open theme in VS Code')->assertDontSee('vscode://', false);
        $this->assertSiteSubpageBreadcrumb($theme, $site, 'Edit theme');
        $ssh = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/ssh")->assertOk()->assertSee('Enable SSH access');
        $this->assertSiteSubpageBreadcrumb($ssh, $site, 'SSH access');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Describe editing and SSH with the site's application copy and guides.
     *
     * @return void
     */
    public function test_editor_and_ssh_pages_use_application_copy_and_guides(): void
    {
        $this->editorCloudflare();
        $this->registerTestApplication('laravel');
        $site = $this->site('laravel');
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$site->developmentEnvironment->id}";
        $ssh = $this->nativeSSHStatus();
        Http::fake(['*/theme-editor' => Http::response($this->themeEditorStatus()),
            '*/development-ssh' => Http::sequence()
                ->push(['path' => '/var/www/html'] + $ssh)
                ->push($ssh)]);
        $editor = $this->get("$path/theme")->assertOk()->assertSee('Edit your development code')
            ->assertSee('Need a terminal, Artisan or Composer?')->assertSee('Commit and push your changes with Git')
            ->assertDontSee('Edit your development theme')->assertDontSee('Environment sync');
        $this->assertSiteSubpageBreadcrumb($editor, $site, 'Edit code');
        $this->get("$path/ssh")->assertOk()->assertSee('run Artisan, Composer and Git')
            ->assertSee('Laravel project root')->assertDontSee('WordPress document root')->assertDontSee('WP-CLI')
            ->assertDontSee('The worker returned invalid SSH connection details.');
        $this->get("$path/ssh/status")->assertStatus(502);
    }

    /**
     * Show each environment's own observed runtime without fetching worker data on page reads.
     *
     * @return void
     */
    public function test_environment_cards_show_the_runtime_reported_by_manual_refresh(): void
    {
        $site = $this->site();
        $stage = $this->stage($site);
        $development = $site->developmentEnvironment;
        $stage->update(['runtime_version' => 'v1.0.0-beta.4']);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->get($path)->assertOk()->assertSee('Not recorded');
        Http::fake(['*/v1/sites/'.$development->worker_site_slug.'/refresh-wordpress' => Http::response(array_replace($this->workerSite(), [
            'title' => 'Updated WordPress title', 'url' => $development->url, 'port' => $development->port,
        ])), '*/v1/sites/'.$development->worker_site_slug => Http::response([
            'application' => 'meros', 'slug' => $development->worker_site_slug, 'title' => 'Example', 'port' => $development->port,
            'url' => $development->url, 'status' => 'ready', 'error' => null,
            'runtime_version' => 'v1.0.0-beta.3', 'mariadb_series' => '10.11',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64),
        ])]);
        $this->post("{$path}/environments/{$development->id}/refresh")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('v1.0.0-beta.3', $development->fresh()->runtime_version);
        $this->assertSame('Updated WordPress title', $development->fresh()->title);
        $this->assertSame('Example', $site->fresh()->title);
        $response = $this->get($path)->assertOk();
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $this->assertTrue($document->loadHTML($response->getContent()));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($document);
        foreach ([$development->id => 'v1.0.0-beta.3', $stage->id => 'v1.0.0-beta.4'] as $id => $version) {
            $this->assertSame($version, $xpath->evaluate('string(//section[@id="environment-'.$id.'"]//dt[text()="Runtime version"]/following-sibling::dd[1])'));
        }
        Http::assertSentCount(2);
    }

    /**
     * Do not read WordPress information when the worker reports a stopped environment.
     *
     * @return void
     */
    public function test_manual_refresh_skips_wordpress_information_when_not_running(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake(['*/v1/sites/example' => Http::response(array_replace($this->workerSite(), [
            'status' => 'stopped', 'url' => $environment->url, 'port' => $environment->port,
        ]))]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/refresh")
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('stopped', $environment->fresh()->status);
        Http::assertSentCount(1);
    }

    /**
     * Surface a failed WordPress refresh without discarding the refreshed environment status.
     *
     * @return void
     */
    public function test_manual_refresh_reports_wordpress_information_errors(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['status' => 'stopped']);
        Http::fake(['*/v1/sites/example/refresh-wordpress' => Http::response(['message' => 'WordPress unavailable'], 409),
            '*/v1/sites/example' => Http::response(array_replace($this->workerSite(), [
                'url' => $environment->url, 'port' => $environment->port,
            ]))]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/refresh")
            ->assertRedirect()->assertSessionHasErrors('worker')->assertSessionMissing('status');
        $this->assertSame('ready', $environment->fresh()->status);
        $this->assertNotNull($environment->fresh()->status_checked_at);
        Http::assertSentCount(2);
    }

    /**
     * Expose idle warnings without treating portal status polling as activity.
     *
     * @return void
     */
    public function test_theme_editor_displays_and_polls_the_worker_idle_deadline_without_opening_a_session(): void
    {
        $this->editorCloudflare();
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/theme";
        $idle = ['idle_timeout_seconds' => 1800, 'idle_warning_seconds' => 300, 'idle_expires_at' => '2026-12-03T12:30:00Z'];
        $status = $this->themeEditorStatus('ready') + $idle + ['private_value' => 'not-for-browser'];
        Http::fake(['*/development-ssh' => Http::response($this->nativeSSHStatus()),
            '*/theme-editor' => Http::sequence()->push($status)->push($status)
                ->push(array_replace($status, ['idle_expires_at' => 'next Friday']))]);
        $this->get($path)->assertOk()->assertSee('Automatic closing')
            ->assertSee('30 minutes without activity')->assertSee('themeEditorIdle(');
        $this->getJson($path.'/status')->assertOk()->assertJson($idle + ['state' => 'ready', 'error' => null])
            ->assertJsonMissingPath('private_value')->assertJsonMissingPath('ssh')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($path.'/status')->assertStatus(502)->assertJsonMissingPath('idle_expires_at')
            ->assertJsonMissingPath('private_value');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Prepare in a new tab and deliver only an uncached one-use browser ticket.
     *
     * @return void
     */
    public function test_browser_theme_editor_prepares_then_hands_off_without_worker_credentials(): void
    {
        $this->editorCloudflare();
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/theme";
        $state = 'stopped';
        Http::fake(function ($request) use (&$state) {
            if (str_ends_with($request->url(), '/browser')) {
                return Http::response(['url' => 'https://editor.example.com/session', 'ticket' => str_repeat('t', 48)]);
            }
            if ($request->method() === 'POST' && $state === 'stopped') {
                $state = 'starting';
            }

            return Http::response($this->themeEditorStatus($state));
        });
        $opening = $this->post($path.'/browser')->assertOk()->assertSee('Getting your theme ready')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSiteSubpageBreadcrumb($opening, $site, 'Opening your theme');
        $this->getJson($path.'/status')->assertOk()->assertJson(['state' => 'starting', 'error' => null]);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/browser'));
        $state = 'ready';
        $this->post($path.'/browser')->assertOk()->assertSee('name="ticket"', false)->assertSee(str_repeat('t', 48))
            ->assertSee('action="https://editor.example.com/session"', false)->assertDontSee(str_repeat('w', 32))
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private');
    }

    /**
     * Prepare the browser transport even when a desktop workspace is already ready.
     *
     * @return void
     */
    public function test_browser_editing_prepares_an_existing_desktop_workspace(): void
    {
        $this->editorCloudflare();
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/theme";
        $preparing = false;
        Http::fake(function ($request) use (&$preparing) {
            if ($request->method() === 'POST') {
                $preparing = true;
            }

            return Http::response($this->themeEditorStatus($preparing ? 'starting' : 'ready', true));
        });
        $this->post($path.'/browser')->assertOk()->assertSee('Getting your theme ready');
        $this->assertTrue($preparing);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/browser'));
    }

    /**
     * Reject queued data operations before leaving reservations for an open editor.
     *
     * @return void
     */
    public function test_open_theme_editors_block_data_operations_before_reserving_them(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $this->stage($site);
        $state = 'starting';
        Http::fake(function ($request) use (&$state) {
            return Http::response(str_ends_with($request->url(), '/v1/worker')
                ? ['service' => 'aeris-worker', 'api_version' => '1', 'theme_editor_supported' => true]
                : $this->themeEditorStatus($state));
        });
        foreach (['starting', 'ready', 'failed'] as $state) {
            foreach ([
                fn () => app(SiteBackups::class)->queue($site->developmentEnvironment),
                fn () => app(SiteEnvironmentSync::class)->queue($site, 'development', 'staging',
                    ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []]),
                fn () => app(SiteRecoveries::class)->clone($site, 'development', 'staging'),
            ] as $operation) {
                try {
                    $operation();
                    $this->fail('Open editing must block queued data operations.');
                } catch (RuntimeException $exception) {
                    $this->assertStringContainsString('Close theme editing', $exception->getMessage());
                }
            }
        }
        foreach (['site_backups', 'site_sync_runs', 'site_recoveries'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertFalse($site->environments()->whereNotNull('worker_action_pending')->exists());
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Preserve private keys locally and pin the server identity in connection files.
     *
     * @return void
     */
    public function test_development_ssh_accepts_only_public_keys_and_downloads_native_settings(): void
    {
        $this->editorCloudflare();
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $base = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}";
        $path = $base.'/ssh';
        $public = 'ssh-ed25519 '.base64_encode(str_repeat('a', 51));
        $enabled = false;
        $statusUnavailable = false;
        Http::fake([
            '*/theme-editor*' => Http::response($this->themeEditorStatus('ready')),
            '*/development-ssh' => function ($request) use (&$enabled, &$statusUnavailable) {
                if ($request->method() === 'GET' && $statusUnavailable) {
                    return Http::response([], 500);
                }
                if ($request->method() === 'PUT') {
                    $enabled = true;
                }
                if ($request->method() === 'DELETE') {
                    $enabled = false;
                }

                return Http::response($this->nativeSSHStatus($enabled));
            },
        ]);
        CloudflareSSHHostname::create(['site_environment_id' => $environment->id, 'zone_id' => str_repeat('a', 32),
            'hostname' => 'ssh.example.com', 'record_type' => 'A', 'target' => '203.0.113.5',
            'dns_id' => str_repeat('b', 32), 'state' => 'configured']);
        $this->put($base.'/ssh', ['public_keys' => "-----BEGIN OPENSSH PRIVATE KEY-----\nprivate"])
            ->assertSessionHasErrors('public_keys')->assertSessionMissing('_old_input.public_keys');
        Http::assertNothingSent();
        $this->from($path)->put($base.'/ssh', ['public_keys' => $public])->assertRedirect($path)->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/development-ssh') && $request->method() === 'PUT' && $request['public_keys'] === [$public]);
        $this->assertSame([$public], $environment->fresh()->ssh_public_keys);
        $this->get($base.'/ssh/connection/config')->assertOk()
            ->assertSee('StrictHostKeyChecking yes')->assertSee('ForwardAgent no')->assertSee('UserKnownHostsFile ~/.ssh/aeris-')
            ->assertSee('HostName ssh.example.com')->assertDontSee('ProxyCommand')
            ->assertDontSee('StrictHostKeyChecking no')->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->get($base.'/ssh/connection/known-hosts')->assertOk()
            ->assertSee('[ssh.example.com]:18090 ssh-ed25519')->assertHeader('X-Content-Type-Options', 'nosniff');
        $page = $this->get($path)->assertOk()->assertDontSee('vscode://', false)
            ->assertSeeInOrder(['Turn off SSH access', 'Download connection settings', 'Download trusted server key'])
            ->assertSee('ssh -p 18090 www-data@ssh.example.com')
            ->assertSeeInOrder(['<code>cd /var/www/html/public</code> (WordPress Root)',
                '<code>cd /var/www/html/public/wp-content/themes/example</code> (Theme Root)'], false);
        $document = new \DOMDocument;
        $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $actions = $xpath->query('//div[@class="form-actions"][form/button[contains(., "Turn off SSH access")]]')->item(0);
        $this->assertNotNull($actions);
        $this->assertSame(2, $xpath->query('./a', $actions)->length);
        CloudflareSSHHostname::where('site_environment_id', $environment->id)->delete();
        $this->get($path)->assertOk()->assertSee('Turn off SSH access')->assertDontSee('Download connection settings');
        $statusUnavailable = true;
        $this->get($path)->assertOk()->assertSee('Turn off SSH access')->assertDontSee('Download connection settings');
        $statusUnavailable = false;
        $this->delete($base.'/ssh')->assertSessionHasNoErrors();
        $this->assertSame([$public], $environment->fresh()->ssh_public_keys);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/theme-editor'));
    }

    /**
     * Explain that organization permission does not configure worker SSH.
     *
     * @return void
     */
    public function test_unavailable_ssh_includes_worker_configuration_guidance(): void
    {
        $this->editorCloudflare();
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $status = $this->nativeSSHStatus();
        $status['available'] = false;
        $status['unavailable_reason'] = 'Configure an externally reachable SSH bind address and public host.';
        Http::fake(['*/development-ssh' => Http::response($status)]);

        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/ssh")
            ->assertOk()->assertSee($status['unavailable_reason'])
            ->assertSee('Organization permission alone does not configure the worker.')
            ->assertSee('aeris configure')->assertDontSee('Enable SSH access</button>', false);
    }

    /**
     * Enroll uploaded public keys without retaining or sending private key files.
     *
     * @return void
     */
    public function test_native_ssh_accepts_multiple_public_key_uploads_and_rejects_private_files(): void
    {
        $this->editorCloudflare();
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/ssh";
        $first = 'ssh-ed25519 '.base64_encode(str_repeat('a', 51));
        $second = 'ssh-ed25519 '.base64_encode(str_repeat('b', 51));
        Http::fake(['*/development-ssh' => fn ($request) => Http::response($this->nativeSSHStatus($request->method() === 'PUT'))]);
        $this->put($path, ['public_key_files' => [UploadedFile::fake()->createWithContent('private.key', "-----BEGIN OPENSSH PRIVATE KEY-----\nprivate")]])
            ->assertSessionHasErrors('public_keys');
        Http::assertNothingSent();
        $this->put($path, ['public_key_files' => [UploadedFile::fake()->createWithContent('first.pub', $first."\n"),
            UploadedFile::fake()->createWithContent('second.pub', $second)]])->assertSessionHasNoErrors();
        $this->assertSame([$first, $second], $environment->fresh()->ssh_public_keys);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['public_keys'] === [$first, $second]);
    }

    /**
     * Block new access without Cloudflare but keep native shutdown available.
     *
     * @return void
     */
    public function test_native_ssh_enable_is_gated_but_disable_remains_available_without_cloudflare(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/ssh";
        $public = 'ssh-ed25519 '.base64_encode(str_repeat('a', 51));
        Http::fake(['*/development-ssh' => Http::response($this->nativeSSHStatus())]);
        $this->put($path, ['public_keys' => $public])->assertSessionHasErrors('ssh');
        Http::assertNothingSent();
        $this->delete($path)->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/development-ssh'));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/theme-editor'));
    }

    /**
     * Fence data replacement when native SSH remains open despite closed browser editing.
     *
     * @return void
     */
    public function test_native_ssh_is_independently_checked_before_site_data_operations(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1',
            'theme_editor_supported' => true, 'development_ssh_supported' => true]),
            '*/theme-editor' => Http::response($this->themeEditorStatus()),
            '*/development-ssh' => Http::response($this->nativeSSHStatus(true))]);
        $this->expectException(ThemeEditingOpen::class);
        $this->expectExceptionMessage('Turn off SSH access on every environment');
        AerisWorker::forConnection(WorkerConnection::firstOrFail())->assertThemeEditingClosed('example', new MerosApplication, 'example');
    }

    /**
     * Offer SSH outside development only on workers that advertise it, without the editor.
     *
     * @return void
     */
    public function test_staging_ssh_requires_environment_ssh_support_and_keeps_editor_development_only(): void
    {
        $this->editorCloudflare();
        $site = $this->site();
        $stage = $this->stage($site);
        $stage->update(['status' => 'ready']);
        $public = 'ssh-ed25519 '.base64_encode(str_repeat('a', 51));
        $supported = false;
        $enabled = false;
        Http::fake([
            '*/v1/worker' => function () use (&$supported) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'environment_ssh_supported' => $supported]);
            },
            '*/development-ssh' => function ($request) use (&$enabled) {
                $enabled = $request->method() === 'PUT' ? true : ($request->method() === 'DELETE' ? false : $enabled);

                return Http::response($this->nativeSSHStatus($enabled));
            },
        ]);
        $base = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$stage->id}";
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertSee('aria-label="SSH access: Staging"', false);
        $this->get($base.'/theme')->assertNotFound();
        $this->get($base.'/ssh')->assertStatus(409);
        $supported = true;
        $this->get($base.'/ssh')->assertOk()->assertSee('SSH access: Staging')->assertSee('Enable SSH access');
        $this->from($base.'/ssh')->put($base.'/ssh', ['public_keys' => $public])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/v1/sites/'.$stage->worker_site_slug.'/development-ssh'));
        $this->assertSame([$public], $stage->fresh()->ssh_public_keys);
        $this->assertSame([$stage->id], array_map(fn ($environment) => $environment->id,
            array_values(array_filter(SiteEnvironmentOperations::accessCheckedEnvironments($site->fresh()->environments),
                fn ($environment) => $environment->name !== 'development'))));
        $this->delete($base.'/ssh')->assertSessionHasNoErrors();
        $this->assertFalse($enabled);
    }

    /**
     * Restrict customer editing to the site's owners and administrators.
     *
     * @return void
     */

    /**
     * Reject unsafe worker paths and browser destinations before presenting links.
     *
     * @return void
     */
    public function test_theme_editor_rejects_untrusted_paths_and_insecure_remote_handoffs(): void
    {
        $this->editorCloudflare();
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/theme";
        $themePath = "/tmp/theme\nHost unsafe";
        Http::fake(['*/theme-editor' => function () use (&$themePath) {
            return Http::response(array_replace($this->themeEditorStatus(), ['theme_path' => $themePath]));
        }]);
        $this->get($path)->assertOk()->assertSee('invalid theme editor details')->assertDontSee('Open browser editor');
        foreach (['/var/www/html', '/var/www/html/public/wp-content/themes/other'] as $themePath) {
            $this->get($path)->assertOk()->assertSee('invalid theme editor details');
        }
        Http::fake([
            '*/theme-editor/browser' => Http::response(['url' => 'http://remote.example/session', 'ticket' => str_repeat('t', 48)]),
            '*/theme-editor' => Http::response($this->themeEditorStatus('ready')),
        ]);
        $this->post($path.'/browser')->assertRedirect($path)->assertSessionHasErrors('theme_editor');
    }

    /**
     * Accept only the editor folder the site's application defines.
     *
     * @return void
     */
    public function test_theme_editor_expects_the_applications_workspace(): void
    {
        $this->editorCloudflare();
        $site = $this->site('laravel');
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/theme";
        $themePath = '/var/www/html/public/wp-content/themes/example';
        Http::fake(['*/theme-editor' => function () use (&$themePath) {
            return Http::response(array_replace($this->themeEditorStatus(), ['theme_path' => $themePath]));
        }]);
        $this->get($path)->assertOk()->assertSee('invalid theme editor details');
        $themePath = '/var/www/html';
        $this->get($path)->assertOk()->assertDontSee('invalid theme editor details')->assertSee('Open browser editor');
    }

    /**
     * Build public worker editor responses without any runtime credentials.
     *
     * @param  string  $state  Preparation state.
     * @param  bool  $sshEnabled  Whether a human desktop connection is enabled.
     * @return array<string, mixed> Public workspace metadata.
     */
    private function themeEditorStatus(string $state = 'stopped', bool $sshEnabled = false): array
    {
        return ['state' => $state, 'theme_path' => '/var/www/html/public/wp-content/themes/example',
            'browser_available' => true, 'desktop_available' => true,
            'browser_unavailable_reason' => null, 'desktop_unavailable_reason' => null,
            'ssh_host' => 'localhost', 'error' => null,
            'ssh' => ['enabled' => $sshEnabled, 'port' => 18090, 'username' => 'www-data',
                'host_key' => 'ssh-ed25519 '.base64_encode(str_repeat('b', 51)), 'path' => '/var/www/html/public', 'fingerprints' => []]];
    }

    /**
     * Stub provider operations independently of the worker editor state.
     *
     * @return void
     */
    private function editorCloudflare(): void
    {
        $access = Mockery::mock(CloudflareEditorAccess::class);
        $access->shouldReceive('enabled')->andReturn(true);
        $access->shouldReceive('browser')->andReturn('https://editor.example.com');
        $access->shouldReceive('ssh')->andReturn('ssh.example.com');
        $access->shouldReceive('closeBrowser')->andReturnNull();
        $this->app->instance(CloudflareEditorAccess::class, $access);
    }

    /**
     * Build public native SSH status without any worker credentials.
     *
     * @param  bool  $enabled  Native SSH access state.
     * @return array<string, mixed> Native connection and idle metadata.
     */
    private function nativeSSHStatus(bool $enabled = false): array
    {
        return ['enabled' => $enabled, 'available' => true, 'unavailable_reason' => null, 'hostname' => '203.0.113.5',
            'port' => $enabled ? 18090 : 0, 'username' => 'www-data', 'path' => '/var/www/html/public',
            'host_key' => 'ssh-ed25519 '.base64_encode(str_repeat('b', 51)), 'fingerprints' => [],
            'idle_timeout_seconds' => 1800, 'idle_warning_seconds' => 300,
            'idle_expires_at' => $enabled ? now()->addMinutes(30)->toIso8601String() : null, 'idle_warning' => false];
    }

    public function test_backup_requires_downtime_confirmation_and_transfers_verified_worker_bundle(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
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
        $this->assertSame(1, $xpath->query('//div[contains(@class, "environment-actions")]//button[@title="Create backup"]')->length);
        $this->assertSame(0, $xpath->query('//div[contains(@class, "environment-actions")]//details')->length);
        $this->assertSame(1, $xpath->query('//div[@x-data="environmentActions()"]//button[@title="More actions" and @aria-controls="environment-actions-'.$environment->id.'"]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="environment-actions-'.$environment->id.'" and @x-ref="menu" and @role="group"]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmBackup"]//input[@name="downtime" and @value="1"]')->length);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/backup";
        $this->post($path)->assertSessionHasErrors('downtime');
        $this->assertDatabaseCount('site_backups', 0);
        $this->post($path, ['downtime' => '1'])->assertSessionHasNoErrors();
        $backup = SiteBackup::firstOrFail();
        $this->assertSame('backup', $environment->fresh()->worker_action_pending);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertSee('Site activity')->assertSee('Backing up Development')->assertSee('Site task in progress');
        $body = 'example archive bytes';
        Http::fake(function ($request, $options) use ($backup, $body) {
            if ($request->method() === 'POST') {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => 'example', 'state' => 'succeeded',
                    'phase' => 'complete', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'error' => null]);
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_ends_with($request->url(), '/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('', 200);
            }

            return Http::response($this->workerSite());
        });
        app(SiteBackups::class)->reconcile($backup);
        $this->assertSame('ready', $backup->fresh()->state);
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertFalse($backup->fresh()->worker_cleanup_pending);
        $this->assertSame($body, Storage::disk('local')->get('site-backups/'.$backup->id.'.tar.gz'));
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertDontSee('Backup complete.')
            ->assertDontSee('Backup in progress')->assertDontSee('Backup queued.');
    }

    /**
     * Reserve and run backups against an organization-assigned remote environment.
     *
     * @return void
     */
    public function test_individual_backup_uses_the_environment_worker(): void
    {
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        $body = 'remote snapshot';
        Http::fake(function ($request, $options) use ($stage, $body) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1']);
            }
            if ($request->method() === 'POST') {
                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => $stage->worker_site_slug,
                    'state' => 'succeeded', 'phase' => 'complete', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'error' => null]);
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_ends_with($url, '/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('', 200);
            }

            return Http::response(['application' => 'meros', 'slug' => $stage->worker_site_slug, 'title' => 'Example', 'port' => $stage->port,
                'url' => $stage->url, 'status' => 'ready', 'error' => null]);
        });
        $backup = app(SiteBackups::class)->queue($stage->fresh());
        $this->assertSame($remote->id, $backup->worker_connection_id);
        $this->assertSame('ready', app(SiteBackups::class)->reconcile($backup)->state);
        $this->assertSame($body, Storage::disk('local')->get('site-backups/'.$backup->id.'.tar.gz'));
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_starts_with($request->url(), 'https://remote.example/v1/sites/example-stage/backups'));
    }

    /**
     * Load table choices from the source environment's assigned worker.
     *
     * @return void
     */
    public function test_sync_table_choices_use_the_assigned_environment_worker(): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $assignment = $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        Http::fake([
            'https://remote.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true]),
            'https://remote.example/v1/sites/example-stage/tables' => Http::response(['tables' => ['wp_posts']]),
        ]);
        $path = "/organizations/{$organization->id}/sites/{$site->id}/environments/sync/tables/{$stage->id}";
        $this->getJson($path)->assertOk()->assertJsonPath('tables.0', 'wp_posts');
        Http::assertSent(fn ($request) => $request->url() === 'https://remote.example/v1/sites/example-stage/tables');
        $assignment->delete();
        $this->getJson($path)->assertStatus(502);
        Http::assertSentCount(2);
    }

    /**
     * Route remote development editing, SSH access, and administrator creation correctly.
     *
     * @return void
     */
    public function test_remote_development_workspace_and_access_use_its_worker(): void
    {
        $site = $this->site();
        $site->developmentEnvironment->update(['name' => 'production']);
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $development = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example-dev',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://development.example']);
        $editorState = 'stopped';
        Http::fake(function ($request) use (&$editorState) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'theme_editor_supported' => true]);
            }
            if (str_ends_with($url, '/theme-editor')) {
                return Http::response($this->themeEditorStatus($editorState));
            }
            if ($request->method() === 'DELETE' && str_ends_with($url, '/ssh')) {
                return Http::response(['enabled' => false]);
            }
            if (str_ends_with($url, '/wordpress-administrators')) {
                return Http::response(['status' => 'created'], 201);
            }
            $this->fail('Unexpected worker request.');
        });
        app(SiteEnvironmentOperations::class)->assertThemeEditingClosed($site->fresh());
        app(SiteEnvironmentSync::class)->disableSsh($development->fresh());
        $path = "/organizations/{$organization->id}/sites/{$site->id}/environments/{$development->id}";
        $this->get($path.'/theme')->assertOk();
        $this->post($path.'/wordpress-administrators', ['username' => 'admin', 'email' => 'admin@example.test',
            'password' => 'administrator-password', 'password_confirmation' => 'administrator-password'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'https://remote.example/v1/sites/example-dev/ssh');
        Http::assertSent(fn ($request) => $request->url() === 'https://remote.example/v1/sites/example-dev/wordpress-administrators');
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'http://127.0.0.1:8081'));
        $editorState = 'ready';
        try {
            app(SiteEnvironmentOperations::class)->assertThemeEditingClosed($site->fresh());
            $this->fail('An open remote theme editor must block data operations.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Close theme editing', $exception->getMessage());
        }
    }

    public function test_distributed_sync_coordinates_both_workers_and_verifies_safety_backup(): void
    {
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $local = $site->developmentEnvironment->worker_connection_id;
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $local]);
        $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        $run = null;
        $backup = null;
        $bytes = 'selected bundle';
        $safety = 'destination snapshot';
        $uploaded = false;
        Http::fake(function ($request, $options) use (&$run, &$backup, $stage, $bytes, $safety, &$uploaded) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'distributed_sync_supported' => true, 'restores_supported' => true]);
            }
            if (str_ends_with($url, '/distributed-sync/fence')) {
                return Http::response(['operation_id' => $run->id, 'state' => 'held', 'safety_backup_id' => '',
                    'safety_backup_missing' => ! str_starts_with($url, 'https://remote.example')]);
            }
            if (str_ends_with($url, '/distributed-sync/release')) {
                return Http::response(['operation_id' => $run->id, 'state' => 'released',
                    'safety_backup_id' => str_starts_with($url, 'https://remote.example') ? '' : $backup->id, 'safety_backup_missing' => false]);
            }
            if (str_ends_with($url, '/distributed-sync/safety-backup')) {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => 'example', 'state' => 'succeeded',
                    'phase' => 'complete', 'size' => strlen($safety), 'sha256' => hash('sha256', $safety), 'error' => null]);
            }
            if (str_contains($url, '/backups/') && str_ends_with($url, '/bundle')) {
                fwrite($options['sink'], $safety);

                return Http::response('', 200);
            }
            if (str_ends_with($url, '/distributed-sync/'.$run->id.'/bundle')) {
                if ($request->method() === 'GET') {
                    fwrite($options['sink'], $bytes);

                    return Http::response('', 200);
                }
                $uploaded = true;

                return Http::response(['operation_id' => $run->id, 'state' => 'running', 'phase' => 'received',
                    'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'resolved' => false, 'cancel_requested' => false]);
            }
            if (str_contains($url, '/distributed-sync/')) {
                $source = str_starts_with($url, 'https://remote.example');
                $phase = $source ? 'exported' : ($uploaded ? 'received' : 'fenced');
                $state = 'running';
                if (str_ends_with($url, '/import')) {
                    $phase = 'complete';
                    $state = 'succeeded';
                }

                return Http::response(['operation_id' => $run->id, 'state' => $state, 'phase' => $phase,
                    'size' => $phase === 'fenced' ? 0 : strlen($bytes), 'sha256' => hash('sha256', $bytes),
                    'error' => null, 'resolved' => false, 'cancel_requested' => false]);
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_starts_with($url, 'https://remote.example')) {
                return Http::response(['application' => 'meros', 'slug' => $stage->worker_site_slug, 'title' => 'Example', 'port' => $stage->port,
                    'url' => $stage->url, 'status' => 'ready', 'error' => null]);
            }

            return Http::response($this->workerSite());
        });
        $run = app(SiteEnvironmentSync::class)->queue($site->fresh(), 'staging', 'development',
            ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []]);
        $backup = SiteBackup::findOrFail($run->safety_backup_id);
        $result = app(SiteEnvironmentSync::class)->reconcile($run);
        $this->assertSame('succeeded', $result->state);
        $this->assertSame('ready', $backup->fresh()->state);
        $this->assertFalse($backup->fresh()->worker_cleanup_pending);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
        $this->assertSame($safety, Storage::disk('local')->get('site-backups/'.$backup->id.'.tar.gz'));
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/distributed-sync/'.$run->id.'/bundle'));
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/backups/'.$backup->id));
    }

    /**
     * Cross-worker admission requires assignments and both worker capabilities.
     *
     * @param  string  $mode  Missing prerequisite or successful table discovery.
     * @return void
     */
    #[TestWith(['source_unsupported'])]
    #[TestWith(['destination_unsupported'])]
    #[TestWith(['unassigned'])]
    #[TestWith(['valid'])]
    public function test_distributed_sync_admission_checks_both_workers_and_source_tables(string $mode): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => $mode === 'guaranteed'])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $site->developmentEnvironment->worker_connection_id]);
        if ($mode !== 'unassigned') {
            $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        }
        $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        Http::fake(function ($request) use ($mode) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                $source = str_starts_with($url, 'https://remote.example');

                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'restores_supported' => true,
                    'distributed_sync_supported' => ! (($source && $mode === 'source_unsupported') || (! $source && $mode === 'destination_unsupported'))]);
            }
            if ($url === 'https://remote.example/v1/sites/example-stage/tables') {
                return Http::response(['tables' => ['wp_posts']]);
            }
            $this->fail('Unexpected worker request: '.$url);
        });
        $selection = ['theme' => false, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => ['wp_posts']];
        if ($mode === 'valid') {
            $run = app(SiteEnvironmentSync::class)->queue($site->fresh(), 'staging', 'development', $selection);
            $this->assertSame('queued', $run->fresh()->state);
            $this->assertSame($site->developmentEnvironment->id, SiteBackup::findOrFail($run->safety_backup_id)->site_environment_id);
            Http::assertSent(fn ($request) => $request->url() === 'https://remote.example/v1/sites/example-stage/tables');
        } else {
            try {
                app(SiteEnvironmentSync::class)->queue($site->fresh(), 'staging', 'development', $selection);
                $this->fail('Unsafe distributed admission must be rejected.');
            } catch (RuntimeException|HttpException $exception) {
                if ($exception instanceof HttpException) {
                    $this->assertSame(409, $exception->getStatusCode());
                } else {
                    $this->assertNotEmpty($exception->getMessage());
                }
            }
            $this->assertDatabaseCount('site_sync_runs', 0);
            $this->assertDatabaseCount('site_backups', 0);
            if (in_array($mode, ['unassigned', 'guaranteed'], true)) {
                Http::assertNothingSent();
            }
        }
    }

    /**
     * Stop before contacting the destination if the approved operation changes mid-request.
     *
     * @param  string  $changed  Changed approval attribute.
     * @return void
     */
    #[TestWith(['generation'])]
    #[TestWith(['placement'])]
    #[TestWith(['assignment'])]
    #[TestWith(['claim'])]
    #[TestWith(['backup'])]
    #[TestWith(['backup_id'])]
    #[TestWith(['organization'])]
    #[TestWith(['other_assignment'])]
    #[TestWith(['other_claim'])]
    public function test_distributed_sync_rejects_stale_approval_during_fencing(string $changed): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $site->developmentEnvironment->worker_connection_id]);
        $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        $otherWorker = WorkerConnection::create(['name' => 'Third', 'url' => 'https://third.example', 'token' => str_repeat('t', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $otherWorker->id]);
        $otherEnvironment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'example-prod',
            'worker_connection_id' => $otherWorker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18084, 'url' => 'https://production.example']);
        $members = $site->environments()->orderBy('id')->get();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'staging', 'destination' => 'development',
            'state' => 'queued', 'phase' => 'safety_backup', 'operation_generation' => 0,
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []],
            'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all()]);
        $site->environments()->update(['worker_action_pending' => 'sync:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForSync($site->developmentEnvironment->fresh(), $run);
        $run->update(['safety_backup_id' => $backup->id]);
        $replacement = $backup->replicate();
        $replacement->saveOrFail();
        $otherOrganization = Organization::create(['name' => 'Other', 'slug' => 'other']);
        foreach ([$site->developmentEnvironment->worker_connection_id, $remote->id, $otherWorker->id] as $workerId) {
            $otherOrganization->workerAssignments()->create(['worker_connection_id' => $workerId]);
        }
        Http::fake(function ($request) use ($run, $changed, $organization, $remote, $site, $backup, $replacement, $otherOrganization, $otherWorker, $otherEnvironment) {
            if (str_ends_with($request->url(), '/distributed-sync/fence')) {
                match ($changed) {
                    'generation' => $run->fresh()->update(['operation_generation' => 1]),
                    'placement' => $run->fresh()->update(['placement' => []]),
                    'assignment' => $organization->workerAssignments()->where('worker_connection_id', $remote->id)->delete(),
                    'guarantee' => $site->fresh()->update(['reserve_all_environments' => true]),
                    'claim' => $site->developmentEnvironment->update(['worker_claim_confirmed' => false]),
                    'backup' => $backup->fresh()->update(['worker_site_slug' => 'other-slug']),
                    'backup_id' => $run->fresh()->update(['safety_backup_id' => $replacement->id]),
                    'organization' => $site->fresh()->forceFill(['organization_id' => $otherOrganization->id])->saveOrFail(),
                    'other_assignment' => $organization->workerAssignments()->where('worker_connection_id', $otherWorker->id)->delete(),
                    'other_claim' => $otherEnvironment->update(['worker_claim_confirmed' => false]),
                };

                return Http::response(['operation_id' => $run->id, 'state' => 'held', 'safety_backup_id' => '', 'safety_backup_missing' => false]);
            }

            $this->fail('A stale approval must not contact the destination worker.');
        });

        try {
            app(SiteEnvironmentSync::class)->reconcile($run);
            $this->fail('A changed approval must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        Http::assertSentCount(1);
        $this->assertSame('queued', $backup->fresh()->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
    }

    /**
     * Retain portal reservations until both inspected worker releases are confirmed.
     *
     * @return void
     */
    public function test_distributed_sync_release_retries_after_one_worker_release_is_unconfirmed(): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $site->developmentEnvironment->worker_connection_id]);
        $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        $members = $site->environments()->orderBy('id')->get();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'staging', 'destination' => 'development',
            'state' => 'failed', 'phase' => 'failed', 'operation_generation' => 0,
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []],
            'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all()]);
        $site->environments()->update(['worker_action_pending' => 'sync:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForSync($site->developmentEnvironment->fresh(), $run);
        $backup->update(['state' => 'ready', 'worker_cleanup_pending' => true]);
        $run->update(['safety_backup_id' => $backup->id]);
        $failSourceRelease = true;
        $destinationReleased = false;
        Http::fake(function ($request) use ($run, $backup, $stage, &$failSourceRelease, &$destinationReleased) {
            $url = $request->url();
            if (str_ends_with($url, '/distributed-sync/cancel')) {
                return Http::response(['operation_id' => $run->id, 'state' => $destinationReleased
                    && ! str_starts_with($url, 'https://remote.example') ? 'released' : 'inspection_required',
                    'safety_backup_id' => str_starts_with($url, 'https://remote.example') ? '' : $backup->id, 'safety_backup_missing' => false]);
            }
            if (str_ends_with($url, '/distributed-sync/release')) {
                if (str_starts_with($url, 'https://remote.example') && $failSourceRelease) {
                    return Http::response('Unavailable', 503);
                }
                if (! str_starts_with($url, 'https://remote.example')) {
                    $destinationReleased = true;
                }

                return Http::response(['operation_id' => $run->id, 'state' => 'released',
                    'safety_backup_id' => str_starts_with($url, 'https://remote.example') ? '' : $backup->id, 'safety_backup_missing' => false]);
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_starts_with($url, 'https://remote.example')) {
                return Http::response(['application' => 'meros', 'slug' => $stage->worker_site_slug, 'title' => 'Example', 'port' => $stage->port,
                    'url' => $stage->url, 'status' => 'ready', 'error' => null]);
            }

            return Http::response($this->workerSite());
        });

        try {
            app(SiteEnvironmentSync::class)->release($run);
            $this->fail('An unconfirmed source release must retain the portal reservation.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertSame('failed', $run->fresh()->state);
        $this->assertTrue($backup->fresh()->worker_cleanup_pending);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
        $failSourceRelease = false;
        app(SiteEnvironmentSync::class)->release($run->fresh());
        $this->assertSame('cancelled', $run->fresh()->state);
        $this->assertFalse($backup->fresh()->worker_cleanup_pending);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/distributed-sync/release') && $request['inspected'] === true);
    }

    /**
     * Do not release a canceled sync while its destination backup is unsettled.
     *
     * @return void
     */
    public function test_distributed_sync_cancellation_retains_reservations_for_unsettled_backup(): void
    {
        Storage::fake('local');
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $site->developmentEnvironment->worker_connection_id]);
        $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        $members = $site->environments()->orderBy('id')->get();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'staging', 'destination' => 'development',
            'state' => 'queued', 'phase' => 'safety_backup', 'operation_generation' => 0, 'cancel_requested' => true,
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []],
            'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all()]);
        $site->environments()->update(['worker_action_pending' => 'sync:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForSync($site->developmentEnvironment->fresh(), $run);
        $run->update(['safety_backup_id' => $backup->id]);
        $finished = false;
        $body = 'destination snapshot';
        Http::fake(function ($request, $options) use ($run, $backup, $stage, $body, &$finished) {
            $url = $request->url();
            if (str_ends_with($url, '/distributed-sync/cancel')) {
                return Http::response(['operation_id' => $run->id, 'state' => 'held',
                    'safety_backup_id' => str_starts_with($url, 'https://remote.example') ? '' : $backup->id, 'safety_backup_missing' => false]);
            }
            if (str_ends_with($url, '/distributed-sync/release')) {
                return Http::response(['operation_id' => $run->id, 'state' => 'released',
                    'safety_backup_id' => str_starts_with($url, 'https://remote.example') ? '' : $backup->id, 'safety_backup_missing' => false]);
            }
            if (str_ends_with($url, '/distributed-sync/status')) {
                return Http::response(['operation_id' => $run->id, 'state' => 'running', 'phase' => 'fenced',
                    'size' => 0, 'error' => null, 'cancel_requested' => true, 'resolved' => false]);
            }
            if (str_ends_with($url, '/backups/'.$backup->id)) {
                if ($request->method() === 'DELETE') {
                    return Http::response('', 204);
                }

                return Http::response(['operation_id' => $backup->id, 'site_slug' => 'example',
                    'state' => $finished ? 'succeeded' : 'running', 'phase' => $finished ? 'complete' : 'snapshot',
                    'size' => $finished ? strlen($body) : 0, 'sha256' => hash('sha256', $body), 'error' => null]);
            }
            if (str_ends_with($url, '/backups/'.$backup->id.'/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('', 200);
            }
            if (str_starts_with($url, 'https://remote.example')) {
                return Http::response(['application' => 'meros', 'slug' => $stage->worker_site_slug, 'title' => 'Example', 'port' => $stage->port,
                    'url' => $stage->url, 'status' => 'ready', 'error' => null]);
            }

            return Http::response($this->workerSite());
        });

        $result = app(SiteEnvironmentSync::class)->reconcile($run);
        $this->assertSame('queued', $result->state);
        $this->assertSame('running', $backup->fresh()->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/distributed-sync/release'));
        $finished = true;
        $result = app(SiteEnvironmentSync::class)->reconcile($run->fresh());
        $this->assertSame('cancelled', $result->state);
        $this->assertSame('ready', $backup->fresh()->state);
        $this->assertSame($body, Storage::disk('local')->get('site-backups/'.$backup->id.'.tar.gz'));
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/distributed-sync/safety-backup'));
    }

    /**
     * SSH revocation first fences cancellation on both workers.
     *
     * @param  string  $mode  Backup and coordinator state.
     * @return void
     */
    #[TestWith(['not_started'])]
    #[TestWith(['backup_running'])]
    #[TestWith(['busy'])]
    public function test_ssh_revocation_cancels_distributed_sync_before_disabling_access(string $mode): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $site->developmentEnvironment->worker_connection_id]);
        $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        $members = $site->environments()->orderBy('id')->get();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'staging', 'destination' => 'development',
            'state' => 'queued', 'phase' => 'safety_backup', 'operation_generation' => 0,
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []],
            'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all()]);
        $site->environments()->update(['worker_action_pending' => 'sync:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForSync($site->developmentEnvironment->fresh(), $run);
        $run->update(['safety_backup_id' => $backup->id]);
        $backupRunning = $mode === 'backup_running';
        Http::fake(function ($request) use ($run, $backup, $stage, $backupRunning) {
            $url = $request->url();
            $source = str_starts_with($url, 'https://remote.example');
            if (str_contains($url, '/distributed-sync/')) {
                return Http::response(['operation_id' => $run->id, 'state' => $backupRunning ? 'held' : 'released',
                    'safety_backup_id' => ! $source && $backupRunning ? $backup->id : '',
                    'safety_backup_missing' => ! $source && ! $backupRunning]);
            }
            if (str_ends_with($url, '/backups/'.$backup->id)) {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => 'example', 'state' => 'running',
                    'phase' => 'snapshot', 'size' => 0, 'error' => null]);
            }
            if ($request->method() === 'DELETE' && str_ends_with($url, '/ssh')) {
                return Http::response(['enabled' => false]);
            }
            if ($source) {
                return Http::response(['application' => 'meros', 'slug' => $stage->worker_site_slug, 'title' => 'Example', 'port' => $stage->port,
                    'url' => $stage->url, 'status' => 'ready', 'error' => null]);
            }

            return Http::response($this->workerSite());
        });
        if ($mode === 'busy') {
            $lock = Cache::lock('site-sync:'.$site->id, 1100);
            $this->assertTrue($lock->get());
            try {
                app(SiteEnvironmentSync::class)->disableSsh($stage->fresh());
                $this->fail('SSH revocation must wait for the coordinator.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('retry SSH revocation', $exception->getMessage());
            } finally {
                $lock->release();
            }
            Http::assertNothingSent();
        } elseif ($backupRunning) {
            try {
                app(SiteEnvironmentSync::class)->disableSsh($stage->fresh());
                $this->fail('SSH must remain unchanged until the safety backup settles.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('SSH has not been disabled', $exception->getMessage());
            }
            $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
            Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/ssh'));
        } else {
            app(SiteEnvironmentSync::class)->disableSsh($stage->fresh());
            $this->assertSame('cancelled', $run->fresh()->state);
            $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
            Http::assertSent(fn ($request) => $request->method() === 'DELETE'
                && $request->url() === 'https://remote.example/v1/sites/example-stage/ssh');
        }
        $this->assertTrue($run->fresh()->cancel_requested);
        if ($mode !== 'busy') {
            Http::assertSent(fn ($request) => $request->url() === 'https://remote.example/v1/sites/example-stage/distributed-sync/cancel');
            Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:8081/v1/sites/example/distributed-sync/cancel');
        }
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/distributed-sync/safety-backup'));
    }

    /**
     * Cancellation tombstones prove a backup was never started and cannot be started later.
     *
     * @param  bool  $reservedId  Whether the worker recorded an ID before starting the snapshot.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_distributed_sync_cancel_before_backup_creates_a_deletable_unstarted_record(bool $reservedId): void
    {
        Storage::fake('local');
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $site->developmentEnvironment->worker_connection_id]);
        $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        $members = $site->environments()->orderBy('id')->get();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'staging', 'destination' => 'development',
            'state' => 'queued', 'phase' => 'safety_backup', 'operation_generation' => 0, 'cancel_requested' => true,
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []],
            'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all()]);
        $site->environments()->update(['worker_action_pending' => 'sync:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForSync($site->developmentEnvironment->fresh(), $run);
        $run->update(['safety_backup_id' => $backup->id]);
        Http::fake(function ($request) use ($run, $backup, $stage, $reservedId) {
            $url = $request->url();
            if (str_contains($url, '/distributed-sync/')) {
                return Http::response(['operation_id' => $run->id, 'state' => 'released',
                    'safety_backup_id' => $reservedId && ! str_starts_with($url, 'https://remote.example') ? $backup->id : '',
                    'safety_backup_missing' => ! str_starts_with($url, 'https://remote.example')]);
            }
            if (str_starts_with($url, 'https://remote.example')) {
                return Http::response(['application' => 'meros', 'slug' => $stage->worker_site_slug, 'title' => 'Example', 'port' => $stage->port,
                    'url' => $stage->url, 'status' => 'ready', 'error' => null]);
            }

            return Http::response($this->workerSite());
        });

        $this->assertSame('cancelled', app(SiteEnvironmentSync::class)->reconcile($run)->state);
        $this->assertSame('not_started', $backup->fresh()->phase);
        $this->assertSame('failed', $backup->fresh()->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
        app(SiteBackups::class)->delete($backup->fresh());
        $this->assertDatabaseMissing('site_backups', ['id' => $backup->id]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/backups/'));
    }

    /**
     * A resumed operation must not import a receipt that differs from its fenced source.
     *
     * @param  string  $phase  Phase interrupted before import.
     * @return void
     */
    #[TestWith(['transferring'])]
    #[TestWith(['importing'])]
    public function test_distributed_sync_rejects_mismatched_destination_receipt(string $phase): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $site->developmentEnvironment->worker_connection_id]);
        $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        $members = $site->environments()->orderBy('id')->get();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'staging', 'destination' => 'development',
            'state' => 'running', 'phase' => $phase, 'operation_generation' => 0,
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []],
            'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all()]);
        $site->environments()->update(['worker_action_pending' => 'sync:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForSync($site->developmentEnvironment->fresh(), $run);
        $backup->update(['state' => 'ready']);
        $run->update(['safety_backup_id' => $backup->id]);
        Http::fake(function ($request) use ($run) {
            $source = str_starts_with($request->url(), 'https://remote.example');

            return Http::response(['operation_id' => $run->id, 'state' => 'running', 'phase' => $source ? 'exported' : 'received',
                'size' => 12, 'sha256' => str_repeat($source ? 'a' : 'b', 64), 'error' => null,
                'cancel_requested' => false, 'resolved' => false]);
        });

        try {
            app(SiteEnvironmentSync::class)->reconcile($run);
            $this->fail('A mismatched bundle receipt must not be imported.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame($phase, $run->fresh()->phase);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/distributed-sync/import'));
    }

    /**
     * Retry cleanup without discarding the evidence that both worker fences were released.
     *
     * @return void
     */
    public function test_settled_sync_worker_backup_cleanup_is_retried_and_preserves_history(): void
    {
        $site = $this->site();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'staging', 'destination' => 'development', 'state' => 'running']);
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'sync:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForSync($environment->fresh(), $run);
        $backup->update(['state' => 'ready', 'worker_cleanup_pending' => true]);
        $run->update(['safety_backup_id' => $backup->id]);
        $available = false;
        Http::fake(function ($request) use (&$available) {
            return $available ? Http::response('', 204) : Http::response('Unavailable', 503);
        });
        $service = app(SiteBackups::class);
        $this->assertSame(0, $service->retrySyncWorkerCleanup());
        Http::assertNothingSent();
        $run->update(['state' => 'succeeded']);
        $this->assertSame(0, $service->retrySyncWorkerCleanup());
        $this->assertTrue($backup->fresh()->worker_cleanup_pending);
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync/history", ['confirmation' => 'clear'])->assertSessionHasNoErrors();
        $this->assertModelExists($run);
        $available = true;
        $this->assertSame(1, $service->retrySyncWorkerCleanup());
        $this->assertFalse($backup->fresh()->worker_cleanup_pending);
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync/history", ['confirmation' => 'clear'])->assertSessionHasNoErrors();
        $this->assertModelMissing($run);
        $this->assertNotNull(collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command ?? '', 'aeris:sync-backup-cleanup')));
    }

    public function test_distributed_sync_backup_is_retained_on_worker_until_fence_release(): void
    {
        Storage::fake('local');
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'staging', 'destination' => 'development']);
        $environment->update(['worker_action_pending' => 'sync:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForSync($environment->fresh(), $run);
        $fence = ['operation_id' => $run->id, 'role' => 'destination', 'source' => 'staging', 'destination' => 'development',
            'source_slug' => 'stage', 'destination_slug' => $environment->worker_site_slug, 'selection' => ['theme' => true]];
        $body = 'verified destination backup';
        Http::fake(function ($request, $options) use ($backup, $body) {
            if (str_ends_with($request->url(), '/safety-backup')) {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => $backup->worker_site_slug,
                    'state' => 'succeeded', 'phase' => 'complete', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'error' => null]);
            }
            if (str_ends_with($request->url(), '/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('', 200);
            }

            return Http::response($this->workerSite());
        });
        app(SiteBackups::class)->reconcile($backup, $fence);
        $this->assertSame('ready', $backup->fresh()->state);
        $this->assertTrue($backup->fresh()->worker_cleanup_pending);
        $this->assertSame('sync:'.$run->id, $environment->fresh()->worker_action_pending);
        $this->assertSame($body, Storage::disk('local')->get('site-backups/'.$backup->id.'.tar.gz'));
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_backup_integrity_failure_keeps_environment_fenced(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])->assertSessionHasNoErrors();
        $backup = SiteBackup::firstOrFail();
        Http::fake(function ($request, $options) use ($backup) {
            if ($request->method() === 'POST') {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => 'example', 'state' => 'succeeded',
                    'phase' => 'complete', 'size' => 5, 'sha256' => hash('sha256', 'right'), 'error' => null]);
            }
            fwrite($options['sink'], 'wrong');

            return Http::response('', 200);
        });
        try {
            app(SiteBackups::class)->reconcile($backup);
            $this->fail('A corrupt transfer must fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('integrity validation', $exception->getMessage());
        }
        $this->assertSame('backup', $environment->fresh()->worker_action_pending);
        $this->assertSame('transferring', $backup->fresh()->state);
        Storage::disk('local')->assertMissing('site-backups/'.$backup->id.'.tar.gz');
    }

    public function test_backup_rejects_an_inline_or_short_retry_queue_without_reserving_the_environment(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/backup";
        $this->post($path, ['downtime' => '1'])->assertSessionHasErrors('backup');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1050]);
        $this->post($path, ['downtime' => '1'])->assertSessionHasErrors('backup');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertDatabaseCount('site_backups', 0);
    }

    /**
     * Reject an unknown backup disk without silently reserving or using local storage.
     *
     * @return void
     */
    public function test_backup_rejects_an_unconfigured_disk_before_reserving(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200,
            'aeris.backup_disk' => 'missing-archives']);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])
            ->assertSessionHasErrors('backup');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertDatabaseCount('site_backups', 0);
        Http::assertNothingSent();
        config(['aeris.backup_disk' => 'archives', 'filesystems.disks.archives' => ['driver' => 's3']]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])
            ->assertSessionHasErrors('backup');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertDatabaseCount('site_backups', 0);
    }

    /**
     * Reject a disk advertising public visibility before starting a backup.
     *
     * @return void
     */
    public function test_backup_rejects_a_public_disk(): void
    {
        Storage::fake('archives');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200,
            'aeris.backup_disk' => 'archives', 'filesystems.disks.archives' => ['driver' => 'local', 'visibility' => 'public']]);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])
            ->assertSessionHasErrors('backup');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertDatabaseCount('site_backups', 0);
    }

    /**
     * Remove unsupported private ACL headers only for Aeris S3 archive uploads.
     *
     * @return void
     */
    public function test_r2_compatibility_removes_only_backup_upload_acls(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        $middleware = null;
        $handlers = Mockery::mock();
        $handlers->shouldReceive('hasMiddleware')->with('aeris-private-backup-no-acl')->andReturn(false);
        $handlers->shouldReceive('appendInit')->once()->andReturnUsing(function ($callback) use (&$middleware): void {
            $middleware = $callback;
        });
        $client = Mockery::mock();
        $client->shouldReceive('getHandlerList')->andReturn($handlers);
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('getClient')->andReturn($client);
        Storage::set('archives', $disk);
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200,
            'aeris.backup_disk' => 'archives',
            'filesystems.disks.archives' => ['driver' => 's3', 'stream_reads' => true, 'aeris_s3_without_acl' => true]]);
        $site = $this->site();
        app(SiteBackups::class)->queue($site->developmentEnvironment);
        $next = $middleware(fn ($command) => $command);
        foreach (['PutObject', 'CreateMultipartUpload'] as $name) {
            $command = new class(['ACL' => 'private', 'Key' => 'prefix/site-backups/1234-abcd.tar.gz'], $name) extends \ArrayObject
            {
                /**
                 * Create an SDK-like command.
                 *
                 * @param  array  $values  Command parameters.
                 * @param  string  $name  Operation name.
                 * @return void
                 */
                public function __construct(array $values, private string $name)
                {
                    parent::__construct($values);
                }

                /**
                 * Return the operation name.
                 *
                 * @return string Operation name.
                 */
                public function getName(): string
                {
                    return $this->name;
                }
            };
            $this->assertFalse(isset($next($command)['ACL']));
        }
        $other = new class(['ACL' => 'private', 'Key' => 'other/file'], 'PutObject') extends \ArrayObject
        {
            /**
             * Create an SDK-like command.
             *
             * @param  array  $values  Command parameters.
             * @param  string  $name  Operation name.
             * @return void
             */
            public function __construct(array $values, private string $name)
            {
                parent::__construct($values);
            }

            /**
             * Return the operation name.
             *
             * @return string Operation name.
             */
            public function getName(): string
            {
                return $this->name;
            }
        };
        $this->assertSame('private', $next($other)['ACL']);
    }

    /**
     * Verify stored remote bytes rather than trusting a successful stream write.
     *
     * @return void
     */
    public function test_backup_rejects_corruption_after_remote_write(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        $remote = Storage::fake('archives');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200,
            'aeris.backup_disk' => 'archives', 'filesystems.disks.archives' => ['driver' => 'remote-test']]);
        $proxy = Mockery::mock($remote);
        $proxy->shouldReceive('path')->never();
        $proxy->shouldReceive('writeStream')->once()->andReturnUsing(function ($path, $stream, $options) use ($remote) {
            return $remote->put($path, 'wrong bytes', $options);
        });
        Storage::set('archives', $proxy);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])->assertSessionHasNoErrors();
        $backup = SiteBackup::firstOrFail();
        $body = 'right bytes';
        Http::fake(function ($request, $options) use ($backup, $body) {
            if ($request->method() === 'POST') {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => 'example', 'state' => 'succeeded',
                    'phase' => 'complete', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'error' => null]);
            }
            fwrite($options['sink'], $body);

            return Http::response('', 200);
        });
        try {
            app(SiteBackups::class)->reconcile($backup);
            $this->fail('Corrupt stored bytes must not be published.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('integrity validation', $exception->getMessage());
        }
        $this->assertSame('transferring', $backup->fresh()->state);
        $this->assertSame('backup', $environment->fresh()->worker_action_pending);
    }

    public function test_new_environment_copies_only_the_theme_on_the_existing_worker_and_is_not_imported_as_a_separate_site(): void
    {
        $this->mockManagedRouting();
        $this->fakeWorkerCapacity();
        $site = $this->site();
        $childResult = null;
        Http::fake(function ($request) use (&$childResult) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return null;
            }
            if ($request->method() === 'POST') {
                $this->assertSame('site', $request['source']);
                $this->assertSame('example', $request['source_site_slug']);
                $this->assertSame('example', $request['theme_slug']);
                $this->assertTrue($request['auto_port']);
                $childResult = [
                    'application' => 'meros', 'slug' => $request['slug'], 'theme_slug' => 'example', 'source_site_slug' => 'example',
                    'environment' => 'staging', 'title' => 'Example', 'port' => 45679,
                    'url' => $request['public_url'], 'status' => 'provisioning', 'error' => null, 'resources' => $request['resources'],
                ];

                return Http::response($childResult, 202);
            }

            return Http::response([$this->workerSite(), $childResult]);
        });
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments", [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertTrue($child->worker_claim_confirmed);
        $this->assertSame(WorkerConnection::where('name', 'Local')->value('id'), $child->worker_connection_id);
        $this->assertSame(45679, $child->port);
        Queue::assertPushed(ReconcileSiteEnvironment::class, fn ($job) => $job->siteId === $site->id && $job->environmentId === $child->id);

        $this->assertDatabaseCount('sites', 1);
        $this->assertDatabaseCount('site_environments', 2);
    }

    public function test_organization_environment_requires_cloudflare_before_contacting_the_worker(): void
    {
        [$site, $user] = $this->organizationSite();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments", [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0,
        ])->assertRedirect()->assertSessionHasErrors('public_url');
        $this->assertDatabaseCount('site_environments', 1);
        Http::assertNothingSent();
    }

    public function test_environment_creation_shows_an_unavailable_address_without_cloudflare(): void
    {
        [$site, $user] = $this->organizationSite();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")->assertOk()
            ->assertSee('Site address:')->assertSee('unavailable')
            ->assertDontSee('http://localhost (port assigned when created)')
            ->assertDontSee('name="public_url"', false)->assertDontSee('https://user.example');
        Http::assertNothingSent();
    }

    public function test_environment_creation_shows_vanity_as_a_label_when_no_custom_domain_is_available(): void
    {
        $site = $this->site();
        $this->enableDomainRouting($site);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/create";
        $this->get($path)->assertOk()->assertSee('https://example-stage.vanity.example</span>', false)
            ->assertDontSee('name="public_url"', false);
        $this->stage($site);
        $this->get($path)->assertOk()->assertSee('https://example.vanity.example</span>', false)
            ->assertDontSee('name="public_url"', false);
        Http::assertNothingSent();
    }

    public function test_environment_address_dropdown_only_offers_unused_verified_organization_domains(): void
    {
        [$site, $user, $available] = $this->organizationSite();
        $this->enableDomainRouting($site);
        foreach (['unverified', 'changed', 'claimed', 'reserved', 'assigned', 'pending'] as $name) {
            $domain = $site->organization->domains()->create(['hostname' => $name.'.example', 'verification_token' => str_repeat('v', 64)]);
            if ($name !== 'unverified') {
                $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $name === 'changed' ? 'old.example' : $domain->hostname])->saveOrFail();
            }
            if ($name === 'claimed') {
                SiteAddressClaim::create(['hostname' => $domain->hostname, 'site_environment_id' => $site->developmentEnvironment->id]);
            } elseif ($name === 'reserved') {
                $domain->cloudflareHostname()->create(['zone_id' => str_repeat('b', 32), 'request_key' => '11111111-1111-4111-8111-111111111111', 'state' => 'creating']);
            } elseif ($name === 'assigned' || $name === 'pending') {
                $other = $site->organization->sites()->create(['application' => 'meros', 'slug' => $name, 'title' => $name]);
                $other->environments()->create(['name' => 'development', 'worker_site_slug' => $name, 'status' => 'provisioning',
                    $name === 'assigned' ? 'url' : 'pending_url' => 'https://'.$domain->hostname]);
            }
        }
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $domain = $other->domains()->create(['hostname' => 'foreign.example', 'verification_token' => str_repeat('v', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $domain->hostname])->saveOrFail();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $page = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")->assertOk()
            ->assertSee('select name="public_url"', false)->assertDontSee('input name="public_url"', false)
            ->assertSee('value="https://'.$available->hostname.'"', false)
            ->assertSee('https://example-stage.vanity.example</option>', false);
        foreach (['unverified', 'changed', 'claimed', 'reserved', 'assigned', 'pending', 'foreign'] as $name) {
            $page->assertDontSee('https://'.$name.'.example');
        }
        Http::assertNothingSent();
    }

    public function test_environment_creation_rejects_forged_custom_addresses_before_provisioning(): void
    {
        [$site, $user] = $this->organizationSite();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'settings' => ['automatic_domains' => true, 'base_domain' => 'vanity.example']]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments";
        foreach (['https://unverified.example', 'https://user.example/path', 'https://elsewhere.example'] as $url) {
            $this->post($path, ['name' => 'staging', 'public_url' => $url,
                'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
                'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0])
                ->assertSessionHasErrors('public_url');
        }
        $this->assertDatabaseCount('site_environments', 1);
        Http::assertNothingSent();
    }

    public function test_environment_creation_uses_the_selected_verified_custom_address(): void
    {
        $this->fakeWorkerCapacity();
        [$site, $user, $domain] = $this->organizationSite();
        $this->enableDomainRouting($site);
        $routing = Mockery::mock(CloudflareRouting::class, [app(CloudflareApi::class)])->makePartial();
        $routing->shouldReceive('ensureWorkerTunnel')->once()->with($site->rootEnvironment->worker_connection_id);
        $this->app->instance(CloudflareRouting::class, $routing);
        $this->dns($domain);
        Http::fake(['worker.example/v1/sites' => fn ($request) => Http::response([
            'application' => 'meros', 'slug' => $request['slug'], 'title' => 'Example', 'port' => 45679,
            'url' => $request['public_url'], 'status' => 'provisioning', 'environment' => $request['environment'], 'resources' => $request['resources'],
        ], 202)]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments", [
            'name' => 'staging', 'public_url' => 'https://'.$domain->hostname,
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertSame('https://'.$domain->hostname, $child->url);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => $domain->hostname, 'site_environment_id' => $child->id]);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['public_url'] === 'https://'.$domain->hostname && $request['managed_ingress'] === false);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.cloudflare.com'));
    }

    public function test_environment_creation_defaults_to_the_selected_environments_vanity_address(): void
    {
        $this->fakeWorkerCapacity();
        $site = $this->site();
        $workerId = $site->developmentEnvironment->worker_connection_id;
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->with('example', 'staging', $workerId)->andReturn('https://stage-example.vanity.example');
        $routing->shouldReceive('siteUrl')->with('example', 'production', $workerId)->andReturn('https://example.vanity.example');
        $routing->shouldReceive('ensureWorkerTunnel')->once()->with($workerId);
        $routing->shouldReceive('publishSite')->once()->withArgs(fn ($environment) => $environment->name === 'production'
            && $environment->url === 'https://example.vanity.example' && $environment->worker_claim_confirmed);
        $this->app->instance(CloudflareRouting::class, $routing);
        Http::fake(['127.0.0.1:8081/v1/sites' => fn ($request) => Http::response([
            'application' => 'meros', 'slug' => $request['slug'], 'title' => 'Example', 'port' => 45679,
            'url' => $request['public_url'], 'status' => 'provisioning', 'environment' => $request['environment'], 'resources' => $request['resources'],
        ], 202)]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments", [
            'name' => 'production', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['public_url'] === 'https://example.vanity.example' && $request['managed_ingress'] === true);
    }

    public function test_invalid_vanity_configuration_disables_creation_instead_of_showing_localhost(): void
    {
        $site = $this->site();
        $this->enableDomainRouting($site, 'invalid_domain');
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")->assertOk()
            ->assertSee('Site address: unavailable')->assertSee('<fieldset disabled>', false)
            ->assertDontSee('Start development')->assertDontSee('http://localhost (port assigned when created)</span>', false);
        Http::assertNothingSent();
    }

    public function test_environment_removal_controls_only_offer_confirmed_permanent_deletion(): void
    {
        [$site, $user] = $this->organizationSite();
        $managementPath = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->get($managementPath)->assertOk()
            ->assertSee('x-ref="confirmDelete"', false)
            ->assertSee('Type example to confirm')->assertSee('name="confirmation" required', false)
            ->assertSee('Permanently delete site')->assertDontSee('Remove containers (keep data)');

        $site->environments()->create([
            'name' => 'staging', 'worker_site_slug' => 'example-stage', 'worker_claim_confirmed' => true,
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'status' => 'ready', 'port' => 18083, 'url' => 'https://staging.example.test',
        ]);
        $response = $this->get($managementPath)->assertOk()
            ->assertSee('Type example-stage to confirm')->assertSee('Delete environment')
            ->assertSee('not the other environments or site record')->assertDontSee('Remove containers (keep data)');
        $this->assertSame(1, substr_count($response->getContent(), 'x-ref="confirmDelete"'));
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $this->assertTrue($document->loadHTML($response->getContent()));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($document);
        $rootDelete = $xpath->query("//section[@id='environment-{$site->developmentEnvironment->id}']//div[contains(@class, 'environment-actions')]/button[@aria-label='Delete site: Development']");
        $childDelete = $xpath->query("//div[contains(@class, 'environment-actions')]/button[@aria-label='Delete environment: Staging']");
        $this->assertCount(1, $rootDelete);
        $this->assertCount(1, $childDelete);
        $this->assertTrue($rootDelete->item(0)->hasAttribute('disabled'));
        $this->assertSame('Remove other environments first.', $rootDelete->item(0)->getAttribute('title'));
        $this->assertFalse($childDelete->item(0)->hasAttribute('disabled'));
        $response->assertDontSee('>Remove environment</button>', false);

        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('Type example-stage to confirm')->assertSee('Delete environment')
            ->assertDontSee('Remove containers (keep data)');
    }

    /**
     * Offer safe, actionable recovery guidance only for provisioning failures.
     *
     * @return void
     */
    public function test_provisioning_failure_guidance_respects_deletion_and_reservation_state(): void
    {
        [$site] = $this->organizationSite();
        $root = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $root->update(['status' => 'failed', 'error' => "Provisioning failed; inspect the worker's site log before recovery."]);
        $this->get($path)->assertOk()->assertSee('Next steps after provisioning failure')
            ->assertSee('Inspect the worker provisioning log')
            ->assertSee('use Delete site in the environment actions')
            ->assertSee('Preserve any files or database content you need');

        $child = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $root->worker_connection_id, 'worker_claim_confirmed' => true,
            'status' => 'failed', 'error' => 'Worker stopped during provisioning; inspect the site before recovery.',
            'port' => 18083, 'url' => 'https://staging.example.test']);
        $this->get($path)->assertOk()->assertSee('use Delete environment in the environment actions')
            ->assertSee('a root environment cannot be deleted while other environments remain')
            ->assertDontSee('use Delete site in the environment actions');

        $child->update(['worker_claim_confirmed' => false]);
        $this->get($path)->assertOk()->assertSee('Staging was not confirmed on its worker')
            ->assertSee('Worker stopped during provisioning; inspect the site before recovery.')
            ->assertDontSee('use Delete environment in the environment actions');
        $root->update(['error' => 'An unrelated operation failed']);
        $this->get($path)->assertOk()->assertDontSee('Next steps after provisioning failure');
    }

    /**
     * Show each environment's placement in the hosting table.
     *
     * @param  bool  $organizationSite  Whether to render an organization site.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_hosting_details_table_shows_each_environment(bool $organizationSite): void
    {
        $site = $organizationSite ? $this->organizationSite()[0] : $this->site();
        $staging = $this->stage($site);
        $staging->update(['worker_connection_id' => null, 'worker_claim_confirmed' => false, 'port' => null]);
        $path = $organizationSite ? "/organizations/{$site->organization_id}/sites/{$site->id}" : "/organizations/{$site->organization_id}/sites/{$site->id}";
        $response = $this->get($path)->assertOk();

        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $this->assertTrue($document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent()));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($document);
        $table = "//table[@aria-labelledby='hosting-details-heading']";
        $this->assertCount(1, $xpath->query($table));
        $this->assertCount(2, $xpath->query($table.'/tbody/tr'));
        $this->assertSame('Environment type', trim($xpath->evaluate("string($table/thead/tr/th[1])")));
        $this->assertSame('Worker name', trim($xpath->evaluate("string($table/thead/tr/th[2])")));
        $this->assertSame('Worker ID', trim($xpath->evaluate("string($table/thead/tr/th[3])")));
        $this->assertSame('Worker port', trim($xpath->evaluate("string($table/thead/tr/th[4])")));
        $developmentRow = "$table/tbody/tr[th='Development']";
        $stagingRow = "$table/tbody/tr[th='Staging']";
        $this->assertSame($organizationSite ? 'Worker' : 'Local', trim($xpath->evaluate("string($developmentRow/td[1])")));
        $this->assertSame('example', trim($xpath->evaluate("string($developmentRow/td[2])")));
        $this->assertSame('18082', trim($xpath->evaluate("string($developmentRow/td[3])")));
        $this->assertSame('No worker assigned', trim($xpath->evaluate("string($stagingRow/td[1])")));
        $this->assertSame('example-stage', trim($xpath->evaluate("string($stagingRow/td[2])")));
        $this->assertSame('—', trim($xpath->evaluate("string($stagingRow/td[3])")));
        $response->assertDontSee('Rotate automation key');
    }

    public function test_local_portal_does_not_offer_legacy_ssh_rotation(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake();
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/ssh";
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertDontSee('Rotate automation key')->assertDontSee('SSH settings')->assertDontSee('name="public_keys"', false);
        $this->post($path.'/rotate')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_organization_owner_can_create_an_administrator_only_in_the_selected_environment(): void
    {
        [$site, $user] = $this->organizationSite();
        $child = $this->stage($site);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$child->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        Http::fake(['worker.example/v1/sites/example-stage/wordpress-administrators' => Http::response(['status' => 'created'], 201)]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('aria-label="Add WordPress administrator: Staging"', false);
        $administrator = $this->get("$path/create")->assertOk()->assertSee('Example / Staging')->assertSee('full control')
            ->assertSee('name="password_confirmation"', false);
        $this->assertSiteSubpageBreadcrumb($administrator, $site, 'Add WordPress administrator');
        $this->post($path, $credentials)->assertRedirect("/organizations/{$site->organization_id}/sites/{$site->id}#environment-{$child->id}")
            ->assertSessionHas('status')->assertSessionHasNoErrors();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/sites/example-stage/wordpress-administrators')
            && $request['username'] === $credentials['username'] && $request['email'] === $credentials['email']
            && $request['password'] === $credentials['password'] && ! isset($request['password_confirmation']));
        $this->assertStringNotContainsString($credentials['password'], $child->fresh()->toJson());
    }

    public function test_administrator_creation_never_repopulates_passwords_and_reports_uncertain_or_duplicate_results(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            return match ($calls++) {
                0 => Http::response(['error' => 'wordpress_user_exists'], 409),
                1 => Http::response('invalid details', 400),
                2 => Http::response(['status' => 'unexpected'], 201),
                default => throw new ConnectionException('timeout'),
            };
        });
        $this->from("$path/create")->post($path, $credentials)->assertRedirect()
            ->assertSessionHasErrors(['wordpress_admin' => 'That username or email is already in use in this environment. Existing accounts were not changed.'])
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->from("$path/create")->post($path, $credentials)->assertRedirect()
            ->assertSessionHasErrors(['wordpress_admin' => 'WordPress did not accept the username or email address. Check the details and try again.']);
        $this->from("$path/create")->post($path, $credentials)->assertRedirect()
            ->assertSessionHasErrors(['wordpress_admin' => LegacyMessage::text('We could not confirm whether the administrator was created. Check WordPress before trying again, or contact your portal administrator for help.')]);
        $this->from("$path/create")->post($path, $credentials)->assertRedirect()
            ->assertSessionHasErrors(['wordpress_admin' => LegacyMessage::text('We could not confirm whether the administrator was created. Check WordPress before trying again, or contact your portal administrator for help.')])
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->from("$path/create")->post($path, array_replace($credentials, ['password_confirmation' => 'different']))->assertSessionHasErrors('password')
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
    }

    public function test_portal_site_managers_are_scoped_for_wordpress_administrator_creation(): void
    {
        [$site] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        $manager = User::create(['name' => 'Assigned', 'email' => 'assigned@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        Http::fake(['worker.example/*' => Http::response(['status' => 'created'], 201)]);
        $this->actingAs($manager, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("$path/create")->assertOk();
        $this->post($path, $credentials)->assertRedirect()->assertSessionHasNoErrors();
        $manager->organizationAssignments()->delete();
        $this->get("$path/create")->assertNotFound();
        $this->post($path, $credentials)->assertNotFound();
        $manager->update(['role' => PortalRole::ViewOnly]);
        $this->actingAs($manager->fresh(), 'web');
        $this->get("$path/create")->assertForbidden();
        $this->post($path, $credentials)->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_super_admin_can_add_an_administrator_to_a_local_environment(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        Http::fake(['127.0.0.1:8081/*' => Http::response(['status' => 'created'], 201)]);
        $this->get("$path/create")->assertOk()->assertSee('Example / Development');
        $this->post($path, ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'])
            ->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSentCount(1);
    }

    /**
     * Let portal administrators repair routing for an organisation site.
     *
     * @return void
     */
    public function test_site_hosting_card_and_repair_are_available_to_portal_admins(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'default', 'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc', 'state' => 'running',
        ]);
        $route = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'site', 'hostname' => 'dev.example.vanity.example',
            'origin' => 'http://localhost:18082', 'state' => 'configured',
        ]);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('reconcile')->once()->withArgs(fn ($argument) => $argument->id === $route->id);
        $this->app->instance(CloudflareRouting::class, $routing);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertDontSee('Repair site routing')->assertDontSee('Remove vanity route');
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/routes/reconcile")
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    /**
     * Delete an authorized child environment and its owned route.
     *
     * @return void
     */
    public function test_operator_confirms_child_deletion_and_cleans_owned_routing(): void
    {
        [$site, $user] = $this->organizationSite();
        $child = $this->stage($site);
        [$deployment, $route] = $this->deletionRouting($child);
        $this->fakeDeletionRouting($route);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $sitePath = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $deletePath = "$sitePath/environments/{$child->id}";
        $this->get($sitePath)->assertOk()->assertSee('Type example-stage to confirm');
        $this->delete($deletePath, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->from($deletePath)->delete($deletePath, ['confirmation' => $child->worker_site_slug])->assertRedirect($sitePath)->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/sites/example-stage') && $request['confirmation'] === 'example-stage');
        $this->assertModelMissing($child);
        $this->assertModelMissing($route);
        $this->assertModelExists($deployment);
    }

    /**
     * Remove a site's current vanity route before deleting worker data.
     *
     * @return void
     */
    public function test_site_deletion_cleans_owned_vanity_route_and_preserves_tunnel(): void
    {
        $site = $this->site();
        [$deployment, $route] = $this->deletionRouting($site->developmentEnvironment);
        $this->fakeDeletionRouting($route);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->delete($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        Http::assertNothingSent();
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        $this->assertModelMissing($route);
        $this->assertModelExists($deployment);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example/ingress')
            && $request->method() === 'DELETE' && $request['hostname'] === $route->hostname);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/configurations')
            && in_array(['hostname' => 'unrelated.example', 'service' => 'http://localhost:9999'], $request['config']['ingress'], true));
    }

    /**
     * Refuse to delete a DNS record whose ownership marker changed.
     *
     * @return void
     */
    public function test_site_deletion_retains_foreign_dns_and_site(): void
    {
        $site = $this->site();
        [, $route] = $this->deletionRouting($site->developmentEnvironment);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [[
            'id' => str_repeat('c', 32), 'name' => $route->hostname, 'type' => 'CNAME',
            'content' => $route->deployment->tunnel_id.'.cfargotunnel.com', 'comment' => 'customer-owned',
        ]]])]);
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertModelExists($site);
        $this->assertSame('cleanup_deleting', $route->fresh()->state);
        $this->assertNull($site->developmentEnvironment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    /**
     * Do not race a separately started route deletion.
     *
     * @return void
     */
    public function test_site_deletion_does_not_overlap_a_manual_route_deletion(): void
    {
        $site = $this->site();
        [, $route] = $this->deletionRouting($site->developmentEnvironment);
        $route->update(['state' => 'deleting']);
        Http::fake();
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertModelExists($site);
        $this->assertSame('deleting', $route->fresh()->state);
        $this->assertNull($site->developmentEnvironment->fresh()->worker_action_pending);
        Http::assertNothingSent();
    }

    /**
     * Retain the site when custom hostname creation has an unknown outcome.
     *
     * @return void
     */
    public function test_organization_site_deletion_retains_unknown_custom_hostname(): void
    {
        [$site, $user, $domain] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        [$deployment, $route] = $this->deletionRouting($environment);
        $domain->cloudflareHostname()->create([
            'zone_id' => $deployment->zone_id, 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'creating', 'site_environment_id' => $environment->id, 'target_hostname' => $route->hostname,
        ]);
        $this->fakeDeletionRouting($route);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'example'])
            ->assertSessionHasErrors('worker');
        $this->assertModelExists($site);
        $this->assertModelExists($route);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        $this->assertNull($environment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    /**
     * Retry an uncertain provider deletion without repeating a worker deletion.
     *
     * @return void
     */
    public function test_organization_site_deletion_retries_prepared_hostname_cleanup_after_timeout(): void
    {
        [$site, $user, $domain] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        [$deployment, $route] = $this->deletionRouting($environment);
        $customRoute = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'custom', 'hostname' => $domain->hostname,
            'origin' => $route->origin, 'state' => 'configured',
        ]);
        $resource = $domain->cloudflareHostname()->create([
            'zone_id' => $deployment->zone_id, 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'recorded', 'site_environment_id' => $environment->id, 'target_hostname' => $route->hostname,
        ]);
        $resource->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->saveOrFail();
        $environment->update(['url' => 'https://'.$domain->hostname]);
        $this->fakeDeletionRouting($route, $domain->hostname, true);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertSame('cleanup_deleting', $resource->fresh()->state);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertModelExists($site);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example'));
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        $this->assertModelMissing($route);
        $this->assertModelMissing($customRoute);
        $this->assertModelMissing($resource);
        $this->assertModelExists($domain);
        $this->assertNotNull($domain->fresh()->verified_at);
        $this->assertModelExists($deployment);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dns_records') && ($request['name'] ?? null) === $domain->hostname);
    }

    /**
     * Resume an uncertain approved migration cleanup without deleting source data.
     *
     * @return void
     */
    public function test_local_migration_cleanup_retries_custom_timeout_and_preserves_source_fence(): void
    {
        [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery] = $this->migrationCleanupFixture();
        $this->fakeDeletionRouting($route, $domain->hostname, true);
        $cleanup = app(EnvironmentDeletionCleanup::class);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('An uncertain custom-hostname deletion was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertSame('recorded', $hostname->fresh()->state);
        }
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        $this->assertModelExists($route);
        $cleanup->removeForMigration($recovery);
        $cleanup->removeForMigration($recovery);
        $this->assertTrue($recovery->fresh()->routing['local_cleanup_complete']);
        $this->assertModelMissing($route);
        $this->assertModelMissing($customRoute);
        $this->assertModelMissing($hostname);
        $this->assertModelExists($deployment);
        $this->assertModelExists($domain);
        $this->assertNotNull($domain->fresh()->verified_at);
        $this->assertModelExists($site);
        $this->assertSame($environment->worker_connection_id, $environment->fresh()->worker_connection_id);
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dns_records')
            && ($request['name'] ?? null) === $domain->hostname);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example/ingress'));
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/configurations')
            && in_array(['hostname' => 'unrelated.example', 'service' => 'http://localhost:9999'], $request['config']['ingress'], true));
    }

    /**
     * Recover remote partial cleanup when a later owned DNS deletion times out.
     *
     * @return void
     */
    public function test_local_migration_cleanup_retries_after_partial_dns_deletion(): void
    {
        [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery] = $this->migrationCleanupFixture();
        $this->fakeDeletionRouting($route, $domain->hostname, false, true);
        $cleanup = app(EnvironmentDeletionCleanup::class);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('An uncertain DNS deletion was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($route);
            $this->assertModelExists($customRoute);
            $this->assertModelExists($hostname);
        }
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        $cleanup->removeForMigration($recovery);
        $this->assertModelMissing($route);
        $this->assertModelMissing($customRoute);
        $this->assertModelMissing($hostname);
        $this->assertTrue($recovery->fresh()->routing['local_cleanup_complete']);
        $this->assertModelExists($site);
        $this->assertModelExists($deployment);
    }

    /**
     * Retry an unconfirmed worker ingress release without deleting the source site.
     *
     * @return void
     */
    public function test_local_migration_cleanup_retries_worker_ingress_release_timeout(): void
    {
        [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery] = $this->migrationCleanupFixture();
        $this->fakeDeletionRouting($route, $domain->hostname, false, false, true);
        $cleanup = app(EnvironmentDeletionCleanup::class);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('An uncertain worker ingress release was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertModelExists($route);
            $this->assertModelExists($hostname);
        }
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        $cleanup->removeForMigration($recovery);
        $this->assertModelMissing($route);
        $this->assertModelMissing($customRoute);
        $this->assertModelMissing($hostname);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example'));
    }

    /**
     * Reject stale approval, changed placement, incomplete restore and a non-local worker.
     *
     * @return void
     */
    public function test_local_migration_cleanup_rejects_changed_approval_or_placement(): void
    {
        [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery, $destination] = $this->migrationCleanupFixture();
        Http::fake();
        $cleanup = app(EnvironmentDeletionCleanup::class);
        $destination->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('A Cloudflare destination was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($route);
        }
        $destination->forceFill(['cloudflare_enabled' => false])->saveOrFail();
        $environment->update(['port' => $environment->port + 1]);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('A changed source placement was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($customRoute);
        }
        $environment->update(['port' => $environment->port - 1]);
        $entries = $recovery->environments;
        $entries[0]['cleaned'] = false;
        $recovery->update(['environments' => $entries]);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('An incomplete destination was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($hostname);
        }
        $entries[0]['cleaned'] = true;
        $recovery->update(['environments' => $entries]);
        $route->update(['origin' => 'http://localhost:9999']);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('A changed route reservation was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($route);
        }
        $route->update(['origin' => 'http://localhost:'.$environment->port]);
        $recovery->update(['state' => 'failed']);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('A failed migration was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($site);
        }
        $recovery->update(['state' => 'running']);
        $stale = $recovery->fresh();
        $routing = $recovery->routing;
        $routing['manual'] = true;
        $recovery->update(['routing' => $routing]);
        try {
            $cleanup->removeForMigration($stale);
            $this->fail('A stale migration snapshot was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($route);
        }
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        Http::assertNothingSent();
    }

    public function test_child_deletion_does_not_apply_legacy_configuration(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake([
            '*/v1/sites/example-stage' => Http::response(['status' => 'deleted']),
            '*/v1/sites/example/environment-config' => Http::response(['message' => 'Configuration unavailable'], 503),
        ]);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->from("$path/environments/{$child->id}")
            ->delete("$path/environments/{$child->id}", ['confirmation' => $child->worker_site_slug])
            ->assertRedirect($path)->assertSessionHas('status');
        $this->assertModelMissing($child);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-config'));
        $this->get($path)->assertOk();
    }

    public function test_address_change_is_unavailable_without_automatic_cloudflare_routing(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $sitePath = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $input = [
            'expected_url' => $environment->url, 'public_url' => 'https://www.user.example',
            'confirmation' => 'www.user.example',
        ];
        $integration = Integration::create(['provider' => 'cloudflare', 'enabled' => false, 'settings' => ['automatic_domains' => true]]);
        foreach ([false, true] as $enabled) {
            $integration->update(['enabled' => $enabled, 'settings' => ['automatic_domains' => ! $enabled]]);
            $this->get($sitePath)->assertOk()->assertDontSee('Change site address');
            $this->put("$sitePath/environments/{$environment->id}/address", $input)
                ->assertRedirect()->assertSessionHasErrors('public_url');
        }
        $environment->refresh();
        $this->assertSame('https://dev.example.vanity.example', $environment->url);
        $this->assertNull($environment->worker_action_pending);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => 'dev.example.vanity.example', 'site_environment_id' => $environment->id]);
        $this->assertDatabaseMissing('site_address_claims', ['hostname' => 'www.user.example']);
        Http::assertNothingSent();
    }

    /**
     * Reuse address compatibility, confirmation and cutover guards for independent API keys.
     *
     * @return void
     */
    public function test_api_address_changes_require_compatible_routing_and_confirm_the_new_address(): void
    {
        [$site] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $this->withToken(ApiToken::issue('Address automation', ['sites:write'], $site->organization_id)['secret']);
        $path = "/api/v1/sites/{$site->id}/environments/{$environment->id}";
        $input = ['expected_url' => $environment->url, 'public_url' => 'https://custom.example', 'confirmation' => 'custom.example'];
        $this->getJson($path.'/addresses')->assertOk()->assertJsonPath('supported', false);
        $this->putJson($path.'/address', $input)->assertUnprocessable();
        Http::assertNothingSent();
        $this->enableDomainRouting($site);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$environment->worker_connection_id, 'worker_connection_id' => $environment->worker_connection_id,
            'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'state' => 'running',
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc',
        ]);
        $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'custom.example', 'origin' => 'http://localhost:18082', 'state' => 'configured']);
        Http::fake(['worker.example/v1/sites/example/address' => Http::response(array_replace($this->workerSite(), ['url' => 'https://custom.example']))]);
        $this->putJson($path.'/address', array_replace($input, ['confirmation' => 'incorrect']))->assertUnprocessable();
        $this->putJson($path.'/address', array_replace($input, ['expected_url' => 'https://stale.example']))->assertConflict();
        Http::assertNothingSent();
        $this->putJson($path.'/address', $input)->assertOk()->assertJsonPath('data.url', 'https://custom.example');
        $this->assertSame('https://custom.example', $environment->fresh()->url);
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertNull($environment->fresh()->pending_url);
    }

    public function test_lost_address_response_retains_the_reservation_and_can_be_confirmed_without_repeating_the_mutation(): void
    {
        [$site] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $this->enableDomainRouting($site);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$environment->worker_connection_id, 'worker_connection_id' => $environment->worker_connection_id,
            'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'state' => 'running',
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc',
        ]);
        $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'custom.example', 'origin' => 'http://localhost:18082', 'state' => 'configured']);
        Http::fake(['worker.example/v1/sites/example/address' => fn () => throw new ConnectionException('timeout')]);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/address";
        $this->put($path, [
            'expected_url' => $environment->url, 'public_url' => 'https://custom.example',
            'confirmation' => 'custom.example',
        ])->assertSessionHasErrors('address');
        $environment->refresh();
        $this->assertSame('address', $environment->worker_action_pending);
        $this->assertSame('https://custom.example', $environment->pending_url);
        $this->assertSame('https://dev.example.vanity.example', $environment->url);
        Http::fake(['worker.example/v1/sites/example' => Http::response(array_replace($this->workerSite(), ['url' => 'https://custom.example']))]);
        $this->post($path.'/reconcile')->assertRedirect()->assertSessionHas('status');
        $this->assertSame('https://custom.example', $environment->fresh()->url);
        $this->assertNull($environment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/address'));
    }

    public function test_provisioning_does_not_apply_legacy_sync_configuration(): void
    {
        $site = $this->site();
        Http::fake([
            '127.0.0.1:8081/v1/sites/example' => Http::response($this->workerSite()),
            '127.0.0.1:8081/v1/sites/example/environment-config' => Http::response([
                'configured' => true, 'environments' => ['development'], 'pending' => [],
            ]),
        ]);
        (new ReconcileSiteEnvironment($site->id, $site->developmentEnvironment->id))->handle(app(SiteEnvironmentOperations::class));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-config'));
        Http::assertSentCount(1);
    }

    /**
     * Surface exhausted provisioning checks on the affected environment.
     *
     * @return void
     */
    public function test_failed_provisioning_reconciliation_is_visible_on_the_environment(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        (new ReconcileSiteEnvironment($site->id, $environment->id))->failed(new RuntimeException('worker unavailable'));
        $this->assertNotEmpty($environment->fresh()->status_check_error);
    }

    /**
     * Distributed reconciliation uses native sync without claiming legacy configuration.
     *
     * @return void
     */
    public function test_distributed_reconciliation_does_not_apply_legacy_configuration(): void
    {
        $site = $this->site();
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $site->organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $environment = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        Http::fake(['https://remote.example/v1/sites/example-stage' => Http::response([
            'application' => 'meros', 'slug' => 'example-stage', 'title' => 'Example', 'port' => 18083,
            'url' => 'https://stage.example', 'status' => 'ready', 'error' => null,
        ])]);
        (new ReconcileSiteEnvironment($site->id, $environment->id))->handle(app(SiteEnvironmentOperations::class));
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-config'));
    }

    /**
     * The legacy policy endpoint must not pretend to configure distributed sync.
     *
     * @return void
     */
    public function test_distributed_site_rejects_the_legacy_policy_endpoint(): void
    {
        $site = $this->site();
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready']);
        $this->put("/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync", [
            'sync_templates' => '{"development_to_staging":{"theme":true}}',
        ])->assertStatus(405);
        Http::assertNothingSent();
    }

    public function test_operator_recovers_a_completed_lifecycle_without_repeating_the_mutation(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'stop']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([array_replace($this->workerSite(), ['status' => 'stopped'])])]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertSame('stopped', $environment->fresh()->status);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
        Http::assertSentCount(1);
    }

    /**
     * A demo reservation cannot be cleared through ordinary operation recovery.
     *
     * @return void
     */
    public function test_demo_reservation_cannot_be_released_through_operation_recovery(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $fence = 'demo:'.Str::uuid();
        $environment->update(['worker_action_pending' => $fence]);

        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertStatus(409);

        $this->assertSame($fence, $environment->fresh()->worker_action_pending);
        Http::assertNothingSent();
    }

    /**
     * A pending demo purge cannot be mistaken for an ordinary missing-site recovery.
     *
     * @return void
     */
    public function test_demo_purge_reservation_cannot_be_cleared_through_operation_recovery(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => null, 'worker_deletion_pending' => true]);
        DemoRequest::create([
            'idempotency_hash' => hash('sha256', 'demo'), 'site_id' => $site->id,
            'worker_connection_id' => $environment->worker_connection_id, 'restore_id' => (string) Str::uuid(),
            'slug' => $site->slug, 'source_slug' => 'source', 'url' => 'https://demo.example.test',
            'resources' => ResourceAllocations::defaults('development'), 'reset_tables' => [],
            'lifetime_seconds' => 3600, 'provision_by' => now()->addHour(),
        ]);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([])]);

        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertStatus(409);

        $this->assertModelExists($environment);
        $this->assertTrue($environment->fresh()->worker_deletion_pending);
        Http::assertNothingSent();
    }

    /**
     * Inspected resize completion updates desired limits and preserves other edits.
     *
     * @return void
     */
    public function test_inspected_resource_update_merges_confirmed_limits_into_the_saved_plan(): void
    {
        $site = $this->site();
        $plan = ResourcePlans::profiles()['standard'];
        $site->update(['resource_plan' => $plan]);
        $environment = $site->developmentEnvironment;
        $environment->update(['resource_allocation' => $plan['development'], 'worker_action_pending' => 'resources', 'status' => 'stopped',
            'size_snapshot' => ['id' => 'basic', 'name' => 'Basic', 'allocation' => $plan['development']]]);
        $allocation = ResourcePlans::profiles()['lightweight']['development'];
        $staging = ResourcePlans::profiles()['lightweight']['staging'];
        $confirmed = $plan;
        $confirmed['development'] = $allocation;
        Http::fake(['127.0.0.1:8081/v1/sites' => function () use ($site, $plan, $staging, $allocation, $confirmed) {
            $changed = $plan;
            $changed['staging'] = $staging;
            $site->update(['resource_plan' => $changed]);

            return Http::response([array_replace($this->workerSite(), [
                'status' => 'stopped', 'resources' => $allocation, 'resource_plan' => $confirmed,
            ])]);
        }]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($allocation, $environment->fresh()->resource_allocation);
        $this->assertNull($environment->fresh()->size_snapshot);
        $this->assertSame($allocation, $site->fresh()->resource_plan['development']);
        $this->assertSame($staging, $site->fresh()->resource_plan['staging']);
        $this->assertNull($environment->fresh()->worker_action_pending);
        Http::assertSentCount(1);
    }

    /**
     * Recover a resize using the worker identity even when two sizes have equal limits.
     *
     * @return void
     */
    public function test_inspected_resize_replaces_the_old_size_with_the_worker_identity(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $allocation = ResourceAllocations::defaults('development');
        $environment->update(['resource_allocation' => $allocation, 'worker_action_pending' => 'resources', 'status' => 'stopped',
            'size_snapshot' => ['id' => 'basic', 'name' => 'Basic', 'allocation' => $allocation]]);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([array_replace($this->workerSite(), [
            'status' => 'stopped', 'resources' => $allocation, 'size_id' => 'standard',
        ])])]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('standard', $environment->fresh()->size_snapshot['id']);
        $this->assertSame($allocation, $environment->fresh()->size_snapshot['allocation']);
    }

    /**
     * Invalid worker allocation data must not release an uncertain resize.
     *
     * @return void
     */
    public function test_inspected_resource_update_retains_fence_when_worker_allocation_is_invalid(): void
    {
        $site = $this->site();
        $plan = ResourcePlans::profiles()['standard'];
        $site->update(['resource_plan' => $plan]);
        $environment = $site->developmentEnvironment;
        $environment->update(['resource_allocation' => $plan['development'], 'worker_action_pending' => 'resources', 'status' => 'stopped']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([array_replace($this->workerSite(), [
            'status' => 'stopped', 'resources' => ['invalid' => true],
        ])])]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasErrors('recovery');
        $this->assertSame($plan, $site->fresh()->resource_plan);
        $this->assertSame('resources', $environment->fresh()->worker_action_pending);
        Http::assertSentCount(1);
    }

    public function test_operator_only_releases_an_inspected_missing_child_and_preserves_a_worker_owned_reservation(): void
    {
        $site = $this->site();
        $child = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'worker_claim_confirmed' => false, 'status' => 'unknown']);
        Http::fakeSequence()->push([$this->workerSite()])->push([
            array_replace($this->workerSite(), ['slug' => 'example-stage']),
        ]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$child->id}/recover", ['force' => '1',
            'confirmation' => 'example-stage', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($child);
        $child = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'worker_claim_confirmed' => false, 'status' => 'unknown']);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$child->id}/recover", ['force' => '1',
            'confirmation' => 'example-stage', 'inspected' => '1'])->assertRedirect()->assertSessionHasErrors('recovery');
        $this->assertModelExists($child);
        Http::assertSentCount(2);
    }

    /**
     * A definite worker refusal releases the action and explains it once at the top of the page.
     *
     * @return void
     */
    public function test_rejected_start_clears_the_block_and_reports_the_worker_reason(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['status' => 'stopped']);
        Http::fake(['*/v1/sites/example/start' => Http::response(['error' => 'site operation conflicts with its current state: the theme volume is missing'], 409)]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/lifecycle", ['action' => 'start'])
            ->assertRedirect()->assertSessionHasErrors('worker');
        $environment->refresh();
        $this->assertNull($environment->worker_action_pending);
        $this->assertSame('stopped', $environment->status);
        $page = new \DOMDocument;
        $page->loadHTML($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $rows = (new \DOMXPath($page))->query('//*[@data-site-issues]//tr[contains(@class, "site-issue")]');
        $this->assertSame(1, $rows->length);
        $this->assertStringContainsString('The theme volume is missing.', $rows->item(0)->textContent);
        $this->assertSame(1, (new \DOMXPath($page))->query('//*[@data-site-issues]//form[contains(@action, "/lifecycle")][input[@name="action" and @value="start"]]')->length);
    }

    /**
     * Check and fix releases a stale action on worker proof and offers a forced release only when the worker is unreachable.
     *
     * @return void
     */
    public function test_check_and_fix_uses_worker_proof_and_offers_force_when_unreachable(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover";
        $environment->update(['worker_action_pending' => 'start', 'status' => 'stopped']);
        Http::fakeSequence()->push([$this->workerSite()])->whenEmpty(Http::response([], 503));
        $this->post($path)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertSame('ready', $environment->fresh()->status);

        $environment->update(['worker_action_pending' => 'stop']);
        $this->post($path)->assertRedirect()->assertSessionHasErrors('recovery')->assertSessionHas('issue_force', $environment->id);
        $this->assertSame('stop', $environment->fresh()->worker_action_pending);
        $this->post($path, ['force' => '1', 'confirmation' => 'wrong', 'inspected' => '1'])->assertStatus(422);
        $this->assertSame('stop', $environment->fresh()->worker_action_pending);
        $this->post($path, ['force' => '1', 'confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertNotNull($environment->fresh()->status_check_error);
    }

    /**
     * Check and fix adopts an unconfirmed claim when the worker reports the expected, idle site.
     *
     * @return void
     */
    public function test_check_and_fix_adopts_an_unconfirmed_claim_the_worker_proves_idle(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_claim_confirmed' => false, 'worker_action_pending' => 'start', 'status' => 'stopped']);
        Http::fake(['*' => Http::response([$this->workerSite()])]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover")
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($environment->fresh()->worker_claim_confirmed);
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertSame('ready', $environment->fresh()->status);
    }

    /**
     * A pending deletion whose worker cannot be reached can be removed after the operator confirms they inspected it.
     *
     * @return void
     */
    public function test_check_and_fix_offers_forced_removal_of_a_pending_deletion_when_the_worker_is_unreachable(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_deletion_pending' => true]);
        Http::fake(fn () => throw new ConnectionException('Worker offline'));
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover";
        $this->post($path)->assertRedirect()->assertSessionHasErrors('recovery')->assertSessionHas('issue_force', $environment->id);
        $this->assertModelExists($environment);
        $this->travel(5)->minutes();
        $page = $this->withSession(['issue_force' => $environment->id])->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk();
        $page->assertSee('Remove without worker confirmation')->assertSee('Remove record');
        $this->post($path, ['force' => '1', 'confirmation' => 'example', 'inspected' => '1'])
            ->assertRedirect("/organizations/{$site->organization_id}")->assertSessionHasNoErrors();
        $this->assertModelMissing($environment);
        $this->assertModelMissing($site);
    }

    /**
     * Controllers enforce the same role and readiness rules the issue panel uses to offer actions.
     *
     * @return void
     */
    public function test_issue_action_routes_enforce_registry_roles_and_readiness(): void
    {
        $site = $this->site();
        $base = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);
        $run->update(['state' => 'completed', 'phase' => 'complete', 'selection' => ['database' => true], 'finished_at' => now()]);
        $this->post("{$base}/environments/sync/{$run->id}/release", ['confirmation' => 'example', 'inspected' => '1'])->assertStatus(409);

        $backup = SiteBackup::create(['site_id' => $site->id, 'organization_id' => $site->organization_id, 'worker_site_slug' => 'example',
            'site_slug' => 'example', 'environment' => 'development']);
        $manager = User::create(['name' => 'Scoped manager', 'email' => 'scoped@example.test', 'role' => PortalRole::OrganizationManager,
            'password' => 'example-password']);
        $manager->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        $this->actingAs($manager, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("{$base}/emergency-stop/release", ['confirmation' => 'example', 'inspected' => '1'])->assertForbidden();
        $this->post("{$base}/backups/{$backup->id}/cancel-transfer", ['confirmation' => 'example'])->assertForbidden();
    }

    public function test_managed_jobs_reject_visibility_timeouts_that_could_duplicate_long_worker_operations(): void
    {
        config(['queue.connections.database.retry_after' => 180]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('retry_after must exceed 180');
        (new ReconcileSiteEnvironment(1, 1))->onConnection('database')->handle(app(SiteEnvironmentOperations::class));
    }

    public function test_site_deletion_retains_its_pending_fence_on_timeout_and_recovers_verified_absence(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake([
            '127.0.0.1:8081/v1/sites/example' => function () use ($environment) {
                $this->assertTrue($environment->fresh()->worker_deletion_pending);
                throw new ConnectionException('Unknown deletion outcome');
            },
            '127.0.0.1:8081/v1/sites' => Http::response([]),
        ]);
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'example'])
            ->assertRedirect()->assertSessionHasErrors('worker');
        $this->assertTrue($environment->fresh()->worker_deletion_pending);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments", [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0,
        ])->assertStatus(409);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect("/organizations/{$site->organization_id}")->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        $this->assertModelMissing($environment);
    }

    public function test_operator_can_release_an_inspected_vanity_only_organization_reservation_without_a_domain_record(): void
    {
        [$site] = $this->organizationSite();
        $site->developmentEnvironment->update(['worker_claim_confirmed' => false]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/release-reservation",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        Http::assertNothingSent();
    }

    public function test_null_managed_identity_metadata_is_not_accepted_as_an_ordinary_site(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite() + ['source_site_slug' => null]])]);
        $this->expectException(RuntimeException::class);
        (new AerisWorker('http://127.0.0.1:8081', str_repeat('w', 32)))->sites();
    }

    /**
     * Keep environment actions ordered, titled and limited to one refresh control.
     *
     * @return void
     */
    public function test_environment_action_order_and_titles(): void
    {
        $site = $this->site();
        $response = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk();
        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $actions = $xpath->query('//section[@id="environment-'.$site->developmentEnvironment->id.'"]//div[contains(@class, "environment-actions")]/*[self::a or self::button or self::form]');
        $titles = [];
        foreach ($actions as $action) {
            $control = $action->nodeName === 'form' ? $xpath->query('./button', $action)->item(0) : $action;
            $this->assertNotNull($control);
            $this->assertNotSame('', $control->getAttribute('title'));
            $titles[] = $control->getAttribute('title');
        }
        $this->assertSame(['Open', 'Open WP Admin', 'Stop containers', 'Refresh Status', 'Create backup',
            'Clone environment', 'SSH access', 'Open in VS Code', 'Environment runtime',
            'Add WordPress administrator', 'Manage custom domain', 'Delete site'], $titles);
        $response->assertDontSee('/information"', false);
    }

    /**
     * Offer scoped operator domain setup without customer membership or billing gates.
     *
     * @return void
     */
    public function test_operator_can_manage_custom_domains_for_a_scoped_environment(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->enableDomainRouting($site);
        $domain = $site->organization->domains()->create(['hostname' => 'custom.example',
            'verification_token' => str_repeat('a', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $domain->hostname])->saveOrFail();
        $parameters = [$site->organization_id, $site->id, $environment->id];
        $path = route('organizations.sites.environments.domain', $parameters);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('href="'.$path.'"', false)->assertSee('title="Manage custom domain"', false);
        $response = $this->get($path)->assertOk()->assertSee('custom.example')
            ->assertSee('action="'.route('organizations.sites.environments.address.prepare', $parameters).'"', false)
            ->assertSee('href="'.route('organizations.domains', $site->organization_id).'"', false)
            ->assertDontSee('One custom domain is included')->assertDontSee('customer.environment-domain', false);
        $this->assertSiteSubpageBreadcrumb($response, $site, 'Development custom domain');
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->get(route('organizations.sites.environments.domain', [$other->id, $site->id, $environment->id]))
            ->assertNotFound();
        $this->get(route('organizations.sites.environments.domain', [$site->organization_id, $site->id, 99999]))
            ->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_collection_navigation_has_contextual_actions_and_separate_creation_page(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite()])]);
        $this->get("/organizations/{$site->organization_id}")->assertOk()->assertDontSee('Stop containers')
            ->assertDontSee('Update site information')->assertSee('Staging');
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertDontSee('<h2>Site record</h2>', false)
            ->assertSee("environments/{$child->id}/refresh")->assertDontSee("environments/{$child->id}/information")
            ->assertSee('aria-label="Stop containers: Staging"', false)
            ->assertDontSee('aria-label="SSH settings: Staging"', false)
            ->assertSee('name="action" value="stop"', false)
            ->assertSee('Stopping containers…')->assertSee('Refreshing environment status…')
            ->assertSee('<dialog', false)->assertSee('Sync environments')
            ->assertSee('Environment sync')->assertDontSee('Managed synchronization policy')->assertDontSee('name="sync_templates"', false)
            ->assertDontSee('name="public_keys"', false)
            ->assertDontSee('name="admin_user"', false);
        $creation = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")->assertOk()->assertSee('Breadcrumb')
            ->assertSee('name="admin_user"', false)->assertDontSee('name="public_keys"', false)
            ->assertSee('name="size"', false)->assertSee('Choose an environment size')
            ->assertDontSee('<option value="staging"', false)->assertSee('<option value="production"', false);
        $this->assertSiteSubpageBreadcrumb($creation, $site, 'Create environment');
    }

    public function test_legacy_invalid_policy_does_not_restore_the_removed_json_editor(): void
    {
        $site = $this->site();
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $invalid = '{"staging_to_production":{"theme":"invalid"}}';
        $this->from($path)->put("{$path}/environments/sync", ['sync_templates' => $invalid])->assertStatus(405);
        $this->get($path)->assertOk()->assertSee('Environment sync')->assertDontSee('syncPolicyEditor')->assertDontSee(e($invalid), false);
        Http::assertNothingSent();
    }

    public function test_information_updates_the_selected_environment_without_renaming_its_collection(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake(['127.0.0.1:8081/v1/sites/example-stage/refresh-wordpress' => Http::response(array_replace($this->workerSite(), [
            'slug' => 'example-stage', 'title' => 'Staging WordPress title', 'url' => 'https://updated-stage.vanity.example', 'port' => 18083,
        ]))]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$child->id}/information")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Example', $site->fresh()->title);
        $this->assertSame('Staging WordPress title', $child->fresh()->title);
        $this->assertSame('https://updated-stage.vanity.example', $child->fresh()->url);
        $this->assertSame(18083, $child->fresh()->port);
        Http::assertSentCount(1);
    }

    /**
     * Refresh a remote environment only through its assigned worker.
     *
     * @return void
     */
    public function test_information_refresh_uses_the_assigned_remote_worker(): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $assignment = $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $environment = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://stage.example']);
        Http::fake(['https://remote.example/v1/sites/example-stage/refresh-wordpress' => Http::response(array_replace($this->workerSite(), [
            'slug' => 'example-stage', 'title' => 'Remote WordPress title', 'url' => 'https://stage.example', 'port' => 18083,
        ]))]);
        app(SiteEnvironmentOperations::class)->updateInformation($environment->fresh());
        $this->assertSame('Remote WordPress title', $environment->fresh()->title);
        $this->assertSame('Example', $site->fresh()->title);
        Http::assertSentCount(1);
        $assignment->delete();
        try {
            app(SiteEnvironmentOperations::class)->updateInformation($environment->fresh());
            $this->fail('An unassigned worker must not be contacted.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_selective_sync_saves_verified_destination_backup_before_native_copy_without_ssh(): void
    {
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $child = $this->stage($site);
        $starts = 0;
        $backupReady = false;
        $body = 'destination snapshot bytes';
        Http::fake(function ($request, $options) use (&$starts, &$backupReady, $body, $child) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true, 'restores_supported' => true]);
            }
            if (str_ends_with($request->url(), '/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('');
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_ends_with($request->url(), '/backups')) {
                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => 'example-stage',
                    'state' => $backupReady ? 'succeeded' : 'running', 'phase' => $backupReady ? 'complete' : 'exporting',
                    'size' => $backupReady ? strlen($body) : 0, 'sha256' => $backupReady ? hash('sha256', $body) : null, 'error' => null]);
            }
            if (str_ends_with($request->url(), '/environment-sync')) {
                $starts++;
                $this->assertTrue($request['selection']['theme']);
                $this->assertFalse($request['selection']['database']);
                $this->assertFalse(isset($request['private_key']));
                $this->assertSame($body, Storage::disk('local')->get('site-backups/'.SiteBackup::firstOrFail()->id.'.tar.gz'));

                return Http::response(['operation_id' => $request['operation_id'], 'state' => $starts === 1 ? 'running' : 'succeeded', 'error' => null], 202);
            }

            return Http::response(str_ends_with($request->url(), '/example-stage')
                ? array_replace($this->workerSite(), ['slug' => 'example-stage', 'url' => $child->url, 'port' => $child->port])
                : $this->workerSite());
        });
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync/run";
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertDontSee('name="temporary_ssh"', false)->assertSee('full destination safety backup');
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => '1',
            'selection' => ['theme' => '1', 'plugins' => '0', 'uploads' => '0', 'database' => '0']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        $this->assertSame('sync:'.$run->id, $child->fresh()->worker_action_pending);
        Queue::assertPushed(RunSiteEnvironmentSync::class, fn ($job) => $job->runId === $run->id);
        $sync = app(SiteEnvironmentSync::class);
        $this->assertSame('safety_backup', $sync->reconcile($run)->phase);
        $this->assertSame(0, $starts);
        $backupReady = true;
        $this->assertSame('running', $sync->reconcile($run)->state);
        $this->assertSame('sync:'.$run->id, $child->fresh()->worker_action_pending);
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}/backups/{$run->safety_backup_id}", ['confirmation' => 'delete'])->assertSessionHasErrors('backup');
        $run->update(['state' => 'unknown', 'error' => 'Monitoring was interrupted.']);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync/{$run->id}/reconcile", ['resume_monitoring' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('queued', $run->fresh()->state);
        $sync->reconcile($run->fresh());
        $this->assertSame('succeeded', $run->fresh()->state);
        $this->assertNull($child->fresh()->worker_action_pending);
        $this->assertSame(2, $starts);
        $this->assertDatabaseCount('site_backups', 1);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync') && $request['operation_id'] !== $run->id);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/ssh') || str_contains($request->url(), 'environment-config'));
    }

    /**
     * A local pair remains synchronizable when another assigned environment is remote.
     *
     * @param  bool  $revokeDuringBackup  Revoke the remote assignment while backing up.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_local_sync_pair_observes_other_environments_on_their_own_workers(bool $revokeDuringBackup): void
    {
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $stage = $this->stage($site);
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $site->developmentEnvironment->worker_connection_id]);
        $assignment = $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $production = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'example-prod',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18084, 'url' => 'https://production.example']);
        $body = 'destination snapshot';
        Http::fake(function ($request, $options) use ($stage, $production, $body, $revokeDuringBackup, &$assignment) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true, 'restores_supported' => true]);
            }
            if (str_ends_with($url, '/backups')) {
                if ($revokeDuringBackup) {
                    $assignment->delete();
                }

                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => $stage->worker_site_slug,
                    'state' => 'succeeded', 'phase' => 'complete', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'error' => null]);
            }
            if (str_ends_with($url, '/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('');
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_ends_with($url, '/environment-sync')) {
                return Http::response(['operation_id' => $request['operation_id'], 'state' => 'succeeded', 'error' => null]);
            }
            if (str_starts_with($url, 'https://remote.example')) {
                return Http::response(['application' => 'meros', 'slug' => $production->worker_site_slug, 'title' => 'Example', 'port' => $production->port,
                    'url' => $production->url, 'status' => 'ready', 'error' => null]);
            }

            return Http::response(str_ends_with($url, '/example-stage')
                ? array_replace($this->workerSite(), ['slug' => $stage->worker_site_slug, 'url' => $stage->url, 'port' => $stage->port])
                : $this->workerSite());
        });
        $selection = ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []];
        $assignment->delete();
        try {
            app(SiteEnvironmentSync::class)->queue($site, 'development', 'staging', $selection);
            $this->fail('An unassigned environment must prevent site-wide reservations.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        Http::assertNothingSent();
        $assignment = $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $run = app(SiteEnvironmentSync::class)->queue($site, 'development', 'staging', $selection);
        if ($revokeDuringBackup) {
            try {
                app(SiteEnvironmentSync::class)->reconcile($run);
                $this->fail('A revoked assignment must prevent the local copy.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
            Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync'));

            return;
        }
        $this->assertSame('succeeded', app(SiteEnvironmentSync::class)->reconcile($run)->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
        Http::assertSent(fn ($request) => $request->url() === 'https://remote.example/v1/sites/example-prod');
    }

    /**
     * A native sync on a remote worker must target that worker's verified local root.
     *
     * @param  bool  $wrongGroup  The worker reports a different parent.
     * @param  bool  $revokeDuringBackup  Revoke the group worker's assignment during backup.
     * @return void
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function test_remote_worker_local_group_synchronizes_using_its_own_root(bool $wrongGroup, bool $revokeDuringBackup): void
    {
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $organization = Organization::create(['name' => 'Distributed', 'slug' => 'distributed']);
        $site->forceFill(['organization_id' => $organization->id, 'reserve_all_environments' => false])->saveOrFail();
        $remote = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('r', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $site->developmentEnvironment->worker_connection_id]);
        $assignment = $organization->workerAssignments()->create(['worker_connection_id' => $remote->id]);
        $stage = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'remote-stage',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18083, 'url' => 'https://staging.example']);
        $production = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'remote-production',
            'worker_connection_id' => $remote->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18084, 'url' => 'https://production.example']);
        $body = 'destination snapshot';
        Http::fake(function ($request, $options) use ($site, $stage, $production, $body, $wrongGroup, $revokeDuringBackup, $assignment) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true, 'restores_supported' => true]);
            }
            if (str_ends_with($url, '/backups')) {
                if ($revokeDuringBackup) {
                    $assignment->delete();
                }

                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => $production->worker_site_slug,
                    'state' => 'succeeded', 'phase' => 'complete', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'error' => null]);
            }
            if (str_ends_with($url, '/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('');
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_ends_with($url, '/environment-sync')) {
                return Http::response(['operation_id' => $request['operation_id'], 'state' => 'succeeded', 'error' => null]);
            }
            foreach ([$stage, $production] as $member) {
                if (str_ends_with($url, '/v1/sites/'.$member->worker_site_slug)) {
                    $response = ['application' => 'meros', 'slug' => $member->worker_site_slug, 'title' => 'Example', 'port' => $member->port,
                        'url' => $member->url, 'status' => 'ready', 'theme_slug' => $site->slug, 'environment' => $member->name];
                    if ($member->id === $production->id) {
                        $response['source_site_slug'] = $wrongGroup ? 'different-root' : $stage->worker_site_slug;
                    }

                    return Http::response($response);
                }
            }

            return Http::response($this->workerSite());
        });
        $selection = ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []];
        if ($wrongGroup) {
            try {
                app(SiteEnvironmentSync::class)->queue($site, 'staging', 'production', $selection);
                $this->fail('A different worker-local group must not be synchronized.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync'));

            return;
        }
        $run = app(SiteEnvironmentSync::class)->queue($site, 'staging', 'production', $selection);
        if ($revokeDuringBackup) {
            try {
                app(SiteEnvironmentSync::class)->reconcile($run);
                $this->fail('A revoked assignment must prevent the copy.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
            Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync'));

            return;
        }
        $this->assertSame('succeeded', app(SiteEnvironmentSync::class)->reconcile($run)->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
        Http::assertSent(fn ($request) => $request->url() === 'https://remote.example/v1/sites/remote-stage/environment-sync');
    }

    public function test_production_requires_confirmation_and_unresolved_syncs_block_policy_changes(): void
    {
        $site = $this->site();
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync/run",
            ['source' => 'staging', 'destination' => 'production', 'overwrite_confirmation' => '1',
                'selection' => ['theme' => true]])->assertSessionHasErrors('production_confirmation');
        Http::assertNothingSent();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);
        (new RunSiteEnvironmentSync($run->id))->failed(new RuntimeException('Lost monitoring'));
        $this->assertSame('unknown', $run->fresh()->state);
        $this->put("/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync", [
            'sync_templates' => '{"development_to_staging":{"theme":true}}',
        ])->assertStatus(405);
        Http::assertNothingSent();
    }

    /**
     * Native cancellation holds both reservations until an operator inspects the result.
     *
     * @return void
     */
    public function test_ssh_revocation_retains_native_sync_fence_until_inspected_release(): void
    {
        $site = $this->site();
        $stage = $this->stage($site);
        $run = $this->nativeCancellationRun($site);
        Http::fake(function ($request) use ($stage, $run) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'retained_sync_cancellation_supported' => true]);
            }
            if (str_ends_with($url, '/cancel')) {
                return Http::response(['operation_id' => $run->id, 'state' => 'failed', 'error' => 'Cancelled.']);
            }
            if ($request->method() === 'DELETE' && str_ends_with($url, '/ssh')) {
                return Http::response(['enabled' => false]);
            }

            return Http::response(str_ends_with($url, '/example-stage')
                ? array_replace($this->workerSite(), ['slug' => $stage->worker_site_slug, 'url' => $stage->url, 'port' => $stage->port])
                : $this->workerSite());
        });
        try {
            app(SiteEnvironmentSync::class)->disableSsh($site->developmentEnvironment->fresh());
            $this->fail('SSH must wait for inspection of the cancelled sync.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('SSH has not been disabled', $exception->getMessage());
        }
        $this->assertTrue($run->fresh()->cancel_requested);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/cancel') && $request['retain_fence'] === true);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/ssh'));
        $this->assertSame('failed', app(SiteEnvironmentSync::class)->reconcile($run->fresh())->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
        app(SiteEnvironmentSync::class)->release($run->fresh());
        app(SiteEnvironmentSync::class)->disableSsh($site->developmentEnvironment->fresh());
        $this->assertSame('cancelled', $run->fresh()->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/ssh'));
    }

    /**
     * Older workers must not receive cancellation that could release an uninspected failure.
     *
     * @return void
     */
    public function test_native_ssh_cancellation_fails_closed_for_older_workers(): void
    {
        $site = $this->site();
        $this->stage($site);
        $run = $this->nativeCancellationRun($site);
        Http::fake(['127.0.0.1:8081/v1/worker' => Http::response([
            'service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true,
        ])]);
        try {
            app(SiteEnvironmentSync::class)->disableSsh($site->developmentEnvironment->fresh());
            $this->fail('A worker without retained cancellation must not be sent a cancellation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Update the worker', $exception->getMessage());
        }
        $this->assertTrue($run->fresh()->cancel_requested);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
        Http::assertSentCount(1);
        try {
            app(SiteEnvironmentSync::class)->reconcile($run->fresh());
            $this->fail('Monitoring must not start a copy after cancellation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Update the worker', $exception->getMessage());
        }
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync')
            || str_ends_with($request->url(), '/cancel') || str_ends_with($request->url(), '/ssh'));
    }

    /**
     * Record native cancellation even when the coordinator currently holds its lock.
     *
     * @return void
     */
    public function test_native_ssh_cancellation_is_recorded_before_waiting_for_coordinator(): void
    {
        $site = $this->site();
        $this->stage($site);
        $run = $this->nativeCancellationRun($site);
        $lock = Cache::lock('site-sync:'.$site->id, 1100);
        $this->assertTrue($lock->get());
        try {
            app(SiteEnvironmentSync::class)->disableSsh($site->developmentEnvironment->fresh());
            $this->fail('SSH must wait for the coordinator.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('retry SSH revocation', $exception->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertTrue($run->fresh()->cancel_requested);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
        Http::assertNothingSent();
    }

    /**
     * Cancellation recorded during a backup settles the snapshot without starting a copy.
     *
     * @return void
     */
    public function test_native_ssh_cancellation_during_safety_backup_never_starts_sync(): void
    {
        Storage::fake('local');
        $site = $this->site();
        $stage = $this->stage($site);
        $run = $this->nativeCancellationRun($site);
        $run->update(['phase' => 'safety_backup']);
        SiteBackup::findOrFail($run->safety_backup_id)->update(['state' => 'queued']);
        $ready = false;
        $body = 'destination snapshot';
        Http::fake(function ($request, $options) use ($stage, $run, &$ready, $body) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'retained_sync_cancellation_supported' => true]);
            }
            if (str_ends_with($url, '/cancel')) {
                return Http::response(['operation_id' => $run->id, 'state' => 'failed', 'error' => 'Cancelled.']);
            }
            if (str_ends_with($url, '/backups')) {
                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => $stage->worker_site_slug,
                    'state' => $ready ? 'succeeded' : 'running', 'phase' => $ready ? 'complete' : 'snapshot',
                    'size' => $ready ? strlen($body) : 0, 'sha256' => $ready ? hash('sha256', $body) : null, 'error' => null]);
            }
            if (str_ends_with($url, '/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('');
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }

            return Http::response(str_ends_with($url, '/example-stage')
                ? array_replace($this->workerSite(), ['slug' => $stage->worker_site_slug, 'url' => $stage->url, 'port' => $stage->port])
                : $this->workerSite());
        });
        try {
            app(SiteEnvironmentSync::class)->disableSsh($site->developmentEnvironment->fresh());
            $this->fail('SSH must wait for the backup and inspection.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('SSH has not been disabled', $exception->getMessage());
        }
        $this->assertSame('queued', app(SiteEnvironmentSync::class)->reconcile($run->fresh())->state);
        $ready = true;
        $this->assertSame('failed', app(SiteEnvironmentSync::class)->reconcile($run->fresh())->state);
        $this->assertSame('ready', SiteBackup::findOrFail($run->safety_backup_id)->state);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync')
            || ($request->method() === 'DELETE' && str_ends_with($request->url(), '/ssh')));
    }

    /**
     * A cancellation concurrent with successful worker completion retains portal reservations.
     *
     * @return void
     */
    public function test_native_sync_success_racing_ssh_cancellation_stays_reserved(): void
    {
        $site = $this->site();
        $stage = $this->stage($site);
        $run = $this->nativeCancellationRun($site);
        Http::fake(function ($request) use ($run, $stage) {
            if (str_ends_with($request->url(), '/environment-sync')) {
                $run->update(['cancel_requested' => true]);

                return Http::response(['operation_id' => $run->id, 'state' => 'succeeded', 'error' => null]);
            }
            if (str_ends_with($request->url(), '/cancel')) {
                return Http::response(['operation_id' => $run->id, 'state' => 'succeeded', 'error' => null]);
            }

            return Http::response(str_ends_with($request->url(), '/example-stage')
                ? array_replace($this->workerSite(), ['slug' => $stage->worker_site_slug, 'url' => $stage->url, 'port' => $stage->port])
                : $this->workerSite());
        });
        $this->assertSame('unknown', app(SiteEnvironmentSync::class)->reconcile($run)->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'sync:'.$run->id));
        app(SiteEnvironmentSync::class)->release($run->fresh());
        $this->assertSame('succeeded', $run->fresh()->state);
        $this->assertNull($run->fresh()->error);
    }

    /**
     * Verify a production-first collection can add the development slot safely.
     *
     * @return void
     */
    public function test_production_root_can_add_development_without_changing_collection_ownership(): void
    {
        $this->mockManagedRouting();
        $this->fakeWorkerCapacity();
        $site = $this->site();
        $root = $site->rootEnvironment;
        $root->update(['name' => 'production']);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return null;
            }

            return Http::response([
                'application' => 'meros', 'slug' => $request['slug'], 'title' => 'Example', 'environment' => 'development',
                'source_site_slug' => 'example', 'theme_slug' => 'example', 'status' => 'provisioning',
                'port' => 18083, 'url' => $request['public_url'], 'error' => null, 'resources' => $request['resources'],
            ], 202);
        });
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->get("$path/environments/create")->assertOk()
            ->assertSee('<option value="development"', false)->assertDontSee('<option value="production"', false);
        $this->post("$path/environments", ['name' => 'development', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'administrator-password', 'password_confirmation' => 'administrator-password', 'resource_disk_mb' => 0])->assertSessionHasNoErrors();
        $this->assertSame($root->id, $site->fresh()->rootEnvironment->id);
        $this->assertNotSame($root->id, $site->fresh()->developmentEnvironment->id);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['environment'] === 'development' && $request['source_site_slug'] === 'example');
        $this->delete("$path/environments/{$root->id}", ['confirmation' => 'example'])->assertConflict();
        $this->get($path)->assertOk()->assertSee('Remove other environments first.');
    }

    /**
     * Validate actual source identifiers and scope table discovery to its owning site.
     *
     * @return void
     */
    public function test_table_selection_is_validated_against_the_current_source_and_scoped_to_the_site(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $this->stage($site);
        $root = $site->rootEnvironment;
        Http::fake([
            '127.0.0.1:8081/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true, 'restores_supported' => true]),
            '127.0.0.1:8081/v1/sites/example/tables' => Http::response(['tables' => ['wp_posts', 'wp_postmeta']]),
        ]);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments";
        $this->getJson("$path/sync/tables/{$root->id}")->assertOk()->assertJsonPath('tables.0', 'wp_posts');
        $other = Site::create(['application' => 'meros', 'title' => 'Other', 'slug' => 'other']);
        $foreign = $other->environments()->create(['name' => 'production', 'worker_site_slug' => 'other', 'status' => 'ready']);
        $this->getJson("$path/sync/tables/{$foreign->id}")->assertNotFound();
        $input = ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => '1',
            'selection' => ['theme' => false, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => ['wp_missing']]];
        $this->post("$path/sync/run", $input)->assertSessionHasErrors('tables');
        $this->assertDatabaseCount('site_sync_runs', 0);
        $input['selection']['tables'] = ['wp_posts', 'wp_postmeta'];
        $this->post("$path/sync/run", $input)->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        $this->assertSame(['wp_postmeta', 'wp_posts'], $run->selection['tables']);
        $this->assertFalse($run->selection['database']);
        $this->post("$path/sync/run", $input)->assertSessionHasErrors('sync');
        $this->getJson("$path/sync/tables/{$root->id}")->assertConflict();
        $this->assertSame('sync:'.$run->id, $root->fresh()->worker_action_pending);
    }

    /**
     * Retain failed backups and reservations until an operator settles the UUID.
     *
     * @return void
     */
    public function test_failed_safety_backup_never_starts_sync_and_requires_inspected_release(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake(function ($request) use ($child) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true, 'restores_supported' => true]);
            }
            if (str_ends_with($request->url(), '/backups')) {
                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => 'example-stage',
                    'state' => 'failed', 'phase' => 'failed', 'error' => 'Snapshot failed.', 'size' => 0, 'sha256' => null]);
            }
            if (str_ends_with($request->url(), '/cancel')) {
                return Http::response(['operation_id' => SiteSyncRun::firstOrFail()->id, 'state' => 'failed', 'error' => 'Cancelled.']);
            }

            return Http::response(str_ends_with($request->url(), '/example-stage')
                ? array_replace($this->workerSite(), ['slug' => 'example-stage', 'url' => $child->url, 'port' => $child->port])
                : $this->workerSite());
        });
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments";
        $this->post("$path/sync/run", ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => '1',
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false]])->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        $this->assertSame('failed', app(SiteEnvironmentSync::class)->reconcile($run)->state);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync'));
        $this->assertSame('sync:'.$run->id, $child->fresh()->worker_action_pending);
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertSee('No synchronization was started.')
            ->assertSee('Release after inspection')->assertDontSee(' data-sync-active ', false);
        $this->post("$path/sync/{$run->id}/release", ['confirmation' => 'example'])->assertSessionHasErrors('inspected');
        $this->post("$path/sync/{$run->id}/release", ['confirmation' => 'example', 'inspected' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $run->fresh()->state);
        $this->assertNull($child->fresh()->worker_action_pending);
        $this->assertNotNull(SiteBackup::find($run->safety_backup_id));
    }

    /**
     * Reject unsafe or empty choices before reserving any destination snapshot.
     *
     * @return void
     */
    public function test_invalid_selections_and_legacy_workers_never_reserve_a_sync(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $this->stage($site);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync/run";
        $base = ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => '1'];
        $empty = ['theme' => false, 'plugins' => false, 'uploads' => false, 'database' => false];
        $this->post($path, $base + ['selection' => $empty])->assertSessionHasErrors('sync');
        $this->post($path, $base + ['selection' => array_replace($empty, ['database' => true, 'tables' => ['wp_posts']])])->assertSessionHasErrors('sync');
        $this->post($path, $base + ['selection' => $empty + ['tables' => ['wp_posts;DROP']]])->assertSessionHasErrors('tables.0');
        Http::assertNothingSent();
        Http::fake(['127.0.0.1:8081/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        $this->post($path, $base + ['selection' => array_replace($empty, ['theme' => true])])->assertSessionHasErrors('sync');
        $this->assertDatabaseCount('site_sync_runs', 0);
        $this->assertDatabaseCount('site_backups', 0);
        $this->assertNull($site->rootEnvironment->worker_action_pending);
    }

    /**
     * Enable verified Cloudflare domains on the site's worker.
     *
     * @param  Site  $site  The site whose worker is enabled.
     * @param  string  $zoneName  The verified zone name.
     * @return void
     */
    private function enableDomainRouting(Site $site, string $zoneName = 'vanity.example'): void
    {
        $site->developmentEnvironment->workerConnection->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
                'zone_name' => $zoneName, 'instance_id' => 'test'],
        ]);
    }

    /**
     * Provide managed addresses without contacting Cloudflare in unrelated provisioning tests.
     *
     * @return void
     */
    private function mockManagedRouting(): void
    {
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->andReturnUsing(fn ($slug, $name) => "https://{$slug}-{$name}.example.test");
        $routing->shouldReceive('ensureWorkerTunnel')->zeroOrMoreTimes();
        $routing->shouldReceive('publishSite')->zeroOrMoreTimes();
        $this->app->instance(CloudflareRouting::class, $routing);
    }

    /**
     * Create an owned route for deletion tests.
     *
     * @param  SiteEnvironment  $environment  The route's environment.
     * @return array The deployment and route.
     */
    private function deletionRouting(SiteEnvironment $environment): array
    {
        $environment->workerConnection->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
                'zone_name' => 'vanity.example', 'instance_id' => 'test'],
        ]);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$environment->worker_connection_id, 'worker_connection_id' => $environment->worker_connection_id,
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc', 'state' => 'running',
        ]);
        $route = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => parse_url($environment->url, PHP_URL_HOST), 'origin' => 'http://localhost:'.$environment->port,
            'dns_id' => str_repeat('c', 32), 'state' => 'configured',
        ]);

        return [$deployment, $route];
    }

    /**
     * Create a restored local-mode migration with a prepared source hostname.
     *
     * @return array The source, owned resources and approved migration.
     */
    private function migrationCleanupFixture(): array
    {
        [$site, $user, $domain] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        [$deployment, $route] = $this->deletionRouting($environment);
        $customRoute = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'custom', 'hostname' => $domain->hostname,
            'origin' => $route->origin, 'state' => 'configured',
        ]);
        $hostname = $domain->cloudflareHostname()->create([
            'zone_id' => $deployment->zone_id, 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'recorded', 'site_environment_id' => $environment->id, 'target_hostname' => $route->hostname,
        ]);
        $hostname->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->saveOrFail();
        $destination = WorkerConnection::create(['name' => 'Destination', 'url' => 'https://destination.example', 'token' => str_repeat('d', 32)]);
        $snapshots = $deployment->routes()->orderBy('id')->get()->map(fn ($item) => $item->only([
            'id', 'site_environment_id', 'cloudflare_deployment_id', 'kind', 'hostname', 'origin', 'origin_request', 'dns_id',
        ]))->all();
        $recovery = SiteRecovery::create([
            'site_id' => $site->id, 'kind' => 'migration', 'state' => 'running', 'destination_worker_id' => $destination->id,
            'environments' => [[
                'environment_id' => $environment->id, 'name' => $environment->name, 'slug' => $environment->worker_site_slug,
                'worker_id' => $environment->worker_connection_id, 'url' => $environment->url, 'port' => $environment->port,
                'cleaned' => true, 'result' => ['application' => 'meros', 'slug' => $environment->worker_site_slug, 'status' => 'ready',
                    'port' => 19082, 'url' => 'http://localhost:19082'],
            ]],
            'routing' => ['routes' => $snapshots, 'address_mode' => 'local', 'complete' => false],
        ]);
        $environment->update(['worker_action_pending' => 'recovery:'.$recovery->id]);

        return [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery, $destination];
    }

    /**
     * Simulate owned Cloudflare and worker operations without contacting real services.
     *
     * @param  CloudflareRoute  $route  The route being deleted.
     * @param  string|null  $custom  An optional prepared customer hostname.
     * @param  bool  $failFirst  Simulate an uncertain first custom-hostname deletion.
     * @param  bool  $failDnsFirst  Simulate an uncertain first owned DNS deletion.
     * @param  bool  $failReleaseFirst  Simulate an uncertain worker ingress release.
     * @return void
     */
    private function fakeDeletionRouting($route, ?string $custom = null, bool $failFirst = false, bool $failDnsFirst = false, bool $failReleaseFirst = false): void
    {
        $dnsPresent = true;
        $customPresent = $custom !== null;
        $ingress = [['hostname' => $route->hostname, 'service' => $route->origin],
            ['hostname' => 'unrelated.example', 'service' => 'http://localhost:9999'], ['service' => 'http_status:404']];
        if ($custom !== null) {
            $ingress[] = ['hostname' => $custom, 'service' => $route->origin];
        }
        Http::fake(function ($request) use ($route, $custom, &$customPresent, &$failFirst, &$failDnsFirst, &$failReleaseFirst, &$dnsPresent, &$ingress) {
            $url = $request->url();
            if (str_contains($url, '/custom_hostnames')) {
                if ($request->method() === 'DELETE') {
                    $customPresent = false;
                    if ($failFirst) {
                        $failFirst = false;
                        throw new ConnectionException('timeout');
                    }

                    return Http::response(['id' => '11111111-1111-4111-8111-111111111111']);
                }

                return Http::response(['success' => true, 'result' => $customPresent ? [[
                    'id' => '11111111-1111-4111-8111-111111111111', 'hostname' => $custom,
                    'custom_origin_server' => $route->hostname,
                ]] : []]);
            }
            if (str_contains($url, 'dns_records')) {
                if ($request->method() === 'DELETE') {
                    $dnsPresent = false;
                    if ($failDnsFirst) {
                        $failDnsFirst = false;
                        throw new ConnectionException('timeout');
                    }

                    return Http::response(['id' => str_repeat('c', 32)]);
                }

                return Http::response(['success' => true, 'result' => $dnsPresent ? [[
                    'id' => str_repeat('c', 32), 'name' => $route->hostname, 'type' => 'CNAME',
                    'content' => $route->deployment->tunnel_id.'.cfargotunnel.com', 'comment' => 'aeris:test:route:'.$route->id,
                ]] : []]);
            }
            if (str_contains($url, '/configurations')) {
                if ($request->method() === 'PUT') {
                    $ingress = $request['config']['ingress'];
                }

                return Http::response(['success' => true, 'result' => ['config' => ['ingress' => $ingress]]]);
            }
            if (str_ends_with($url, '/ingress')) {
                if ($failReleaseFirst) {
                    $failReleaseFirst = false;
                    throw new ConnectionException('timeout');
                }

                return Http::response(['status' => 'released']);
            }
            if (str_ends_with($url, '/environment-config')) {
                return Http::response(['configured' => true, 'environments' => ['development'], 'pending' => []]);
            }

            return Http::response(['status' => 'deleted']);
        });
    }

    /**
     * Reserve a local native sync with a settled safety backup.
     *
     * @param  Site  $site  Collection containing development and staging.
     * @return SiteSyncRun Reserved synchronization.
     */
    private function nativeCancellationRun(Site $site): SiteSyncRun
    {
        $members = $site->environments()->orderBy('id')->get();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging',
            'state' => 'queued', 'phase' => 'synchronizing', 'operation_generation' => 0,
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []],
            'placement' => $members->map(fn ($member) => $member->only(['id', 'name', 'worker_connection_id', 'worker_site_slug']))->all()]);
        $site->environments()->update(['worker_action_pending' => 'sync:'.$run->id]);
        $backup = app(SiteBackups::class)->reserveForSync($members->firstWhere('name', 'staging')->fresh(), $run);
        $backup->update(['state' => 'ready']);
        $run->update(['safety_backup_id' => $backup->id]);

        return $run;
    }

    private function stage(Site $site): SiteEnvironment
    {
        return $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'port' => 18083, 'url' => 'https://stage.vanity.example']);
    }

    private function sshStatus(bool $enabled = false): array
    {
        return ['enabled' => $enabled, 'port' => 45680, 'username' => 'www-data', 'path' => '/var/www/html/public',
            'host_key' => 'ssh-ed25519 host-public-key', 'fingerprints' => []];
    }

    /**
     * Verify the operator site's complete subpage hierarchy.
     *
     * @param  TestResponse  $response  Rendered subpage.
     * @param  Site  $site  Owning site.
     * @param  string  $page  Current subpage label.
     * @return void
     */
    private function assertSiteSubpageBreadcrumb(TestResponse $response, Site $site, string $page): void
    {
        $organizationUrl = route('organizations.show', $site->organization_id);
        $siteUrl = route('organizations.sites.show', [$site->organization_id, $site->id]);
        $response->assertSee('<nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.$organizationUrl.'">'.e($site->organization->name).'</a> / <a href="'.$organizationUrl.'">Sites</a> / <a href="'.$siteUrl.'">'.e($site->title).'</a> / <span aria-current="page">'.e($page).'</span></nav>', false);
    }

    /**
     * Create a ready development site on the local worker.
     *
     * @param  string  $application  Registered application ID.
     * @return Site
     */
    private function site(string $application = 'meros'): Site
    {
        $organization = Organization::create(['name' => 'Site owner', 'slug' => 'site-owner']);
        $worker = WorkerConnection::where('name', 'Local')->value('id');
        $organization->workerAssignments()->create(['worker_connection_id' => $worker]);
        $site = $organization->sites()->create(['application' => $application, 'title' => 'Example', 'slug' => 'example', 'resource_plan' => ResourcePlans::fromAllocation(
            ResourceAllocations::defaults('development'), 'development',
        )]);
        $environment = $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'example', 'worker_claim_confirmed' => true,
            'worker_connection_id' => $worker,
            'status' => 'ready', 'port' => 18082, 'url' => 'https://dev.example.vanity.example',
        ]);
        SiteAddressClaim::create(['hostname' => 'dev.example.vanity.example', 'site_environment_id' => $environment->id]);

        return $site;
    }

    private function organizationSite(): array
    {
        $site = $this->site();
        $organization = $site->organization;
        $organization->update(['name' => 'User', 'slug' => 'user']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('s', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site->developmentEnvironment->update(['worker_connection_id' => $worker->id]);
        $user = User::factory()->create(['role' => 'super_admin']);
        $domain = $organization->domains()->create(['hostname' => 'user.example', 'verification_token' => str_repeat('v', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $domain->hostname])->saveOrFail();

        return [$site->fresh(), $user, $domain];
    }

    private function workerSite(): array
    {
        return [
            'application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 18082,
            'url' => 'https://dev.example.vanity.example', 'status' => 'ready', 'error' => null,
            'resource_overhead' => ['cpu_millis' => 0, 'memory_mb' => 0],
        ];
    }

    private function dns($domain): void
    {
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->with('_aeris-verification.'.$domain->hostname)
            ->andReturn(['aeris-domain-verification='.$domain->verification_token]);
        $this->app->instance(DomainDns::class, $dns);
    }
}
