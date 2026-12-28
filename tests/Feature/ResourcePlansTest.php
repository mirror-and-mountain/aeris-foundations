<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class ResourcePlansTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Configure scoped portal requests without contacting real workers.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config(['services.aeris_worker.local_portal_enabled' => true]);
        Http::preventStrayRequests();
    }

    /**
     * Accept partial plans but reject unsupported types and unentitled reservations.
     *
     * @return void
     */
    public function test_partial_environment_plans_are_valid_and_charge_only_installed_types(): void
    {
        $production = ResourceAllocations::defaults('production');
        $plan = ['production' => $production];
        $this->assertTrue(ResourcePlans::valid($plan));
        $this->assertFalse(ResourcePlans::valid([]));
        $this->assertFalse(ResourcePlans::valid($plan + ['unknown' => $production]));
        $this->assertSame(ResourcePlans::total($plan), ResourcePlans::reservationTotal($plan, ['production' => 'ready']));

        $this->expectException(ValidationException::class);
        ResourcePlans::reservationTotal($plan, ['staging' => 'ready']);
    }

    /**
     * A production-only reservation remains partial when inspected for migration.
     *
     * @return void
     */
    public function test_production_only_site_preserves_its_entitlements(): void
    {
        $worker = $this->worker();
        $allocation = ResourceAllocations::defaults('production');
        $site = Site::create(['application' => 'meros', 'slug' => 'production-only', 'title' => 'Production only',
            'resource_plan' => ['production' => $allocation]]);
        $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'production-only',
            'worker_connection_id' => $worker->id, 'status' => 'ready', 'resource_allocation' => $allocation]);

        $this->assertSame(['production' => $allocation], ResourcePlans::forSite($site));
        $this->assertTrue($site->allowsEnvironment('production'));
        $this->assertFalse($site->allowsEnvironment('staging'));
    }

    /**
     * Keep named profiles valid and consistent between site and environment editors.
     *
     * @return void
     */
    public function test_profiles_have_fixed_complete_reservations_and_reuse_recommendation_floors(): void
    {
        $profiles = ResourcePlans::profiles();
        foreach (['lightweight' => [3800, 6400], 'standard' => [6750, 7168], 'expanded' => [13500, 14336]] as $name => [$cpu, $memory]) {
            $this->assertTrue(ResourcePlans::valid($profiles[$name]));
            $this->assertSame(['cpu_millis' => $cpu, 'memory_mb' => $memory, 'disk_mb' => 0], ResourcePlans::total($profiles[$name]));
            foreach (ResourcePlans::ENVIRONMENTS as $environment) {
                $this->assertSame(ResourceAllocations::profiles($environment)[$name], $profiles[$name][$environment]);
            }
        }
        $this->assertSame($profiles['lightweight'], ResourcePlans::suggest($profiles['standard'], $this->capacity(3800, 6400)));
        $source = $profiles['lightweight'];
        $source['development']['app']['memory_mb'] = 128;
        $this->assertSame($source, ResourcePlans::suggest($source, $this->capacity(3800, 6400)));
    }

    /**
     * Permit smaller reviewed moves without bypassing absolute minima or site slots.
     *
     * @return void
     */
    public function test_fit_to_worker_keeps_absolute_minimums_and_independent_hard_blocks(): void
    {
        $plan = $this->standardPlan();
        $minimum = ResourcePlans::suggest($plan, $this->capacity(140, 224), true);
        $this->assertTrue(ResourcePlans::valid($minimum));
        $this->assertSame(['cpu_millis' => 140, 'memory_mb' => 224, 'disk_mb' => 0], ResourcePlans::total($minimum));
        foreach ([
            $this->capacity(139, 10000),
            $this->capacity(10000, 223),
            array_replace($this->capacity(10000, 10000), ['configured' => false]),
        ] as $blocked) {
            try {
                ResourcePlans::suggest($plan, $blocked, true);
                $this->fail('Automatic fit bypassed a hard capacity restriction.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
        $plan['development']['disk_mb'] = 1;
        $this->expectException(ValidationException::class);
        ResourcePlans::suggest($plan, $this->capacity(1000, 1536), true);
    }

    /**
     * Suggest a complete plan rather than assigning the entire worker to one environment.
     *
     * @return void
     */
    public function test_preview_sizes_all_three_environments_to_live_remaining_capacity_without_reserving(): void
    {
        $worker = $this->worker();
        $capacity = $this->capacity(2500, 5120);
        $capacity['overhead'] = ['cpu_millis' => 400, 'memory_mb' => 410];
        $capacity['new_environment_overhead'] = ['cpu_millis' => 100, 'memory_mb' => 64];
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);

        $response = $this->getJson(route('workers.capacity', $worker))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $plan = $response->json('suggested_plan');
        $this->assertTrue(ResourcePlans::valid($plan));
        $total = ResourcePlans::reservationTotal($plan, ['development' => 'provisioning']);
        $this->assertLessThanOrEqual(2400, $total['cpu_millis']);
        $this->assertLessThanOrEqual(5056, $total['memory_mb']);
        $this->assertSame(['cpu_millis' => 2400, 'memory_mb' => 5056], $response->json('capacity.remaining'));
        $this->assertGreaterThanOrEqual(512, $plan['development']['setup']['memory_mb']);
        $this->assertGreaterThanOrEqual(256, $plan['production']['database']['memory_mb']);
        $this->assertGreaterThan(0, $plan['staging']['app']['memory_mb']);
        $this->assertSame($capacity['overhead'], $response->json('capacity.overhead'));
        $response->assertDontSee($worker->token)->assertJsonMissingPath('capacity.host_id');
        $this->assertDatabaseCount('sites', 0);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/v1/worker'));
    }

    /**
     * Enforce the suggested profile's exact minimum and the independent site ceiling.
     *
     * @return void
     */
    public function test_minimum_profile_thresholds_and_full_site_slots_are_not_bypassed(): void
    {
        $worker = $this->worker();
        $capacity = $this->capacity(1600, 2816);
        Http::fake(['*/v1/worker' => function () use (&$capacity) {
            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity]);
        }]);
        $plan = $this->getJson(route('workers.capacity', $worker))->assertOk()->json('suggested_plan');
        $this->assertSame(['cpu_millis' => 1600, 'memory_mb' => 2816, 'disk_mb' => 0], ResourcePlans::reservationTotal($plan, ['development' => 'provisioning']));
        foreach ([$this->capacity(1599, 2816), $this->capacity(1600, 2815)] as $blocked) {
            $capacity = $blocked;
            $this->getJson(route('workers.capacity', $worker))->assertUnprocessable()
                ->assertJsonStructure(['capacity', 'errors'])->assertJsonMissingPath('suggested_plan');
        }
        $this->assertDatabaseCount('sites', 0);
    }

    /**
     * Advertise exact opted-in sizes even when they do not fit current capacity.
     *
     * @return void
     */
    public function test_preview_does_not_shrink_advertised_sizes_to_fit(): void
    {
        $worker = $this->worker();
        $capacity = $this->capacity(2000, 2048);
        $capacity['size_presets'] = 'recommended';
        Http::fake(['*/v1/worker' => function () use (&$capacity) {
            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity]);
        }]);
        $response = $this->getJson(route('workers.capacity', $worker))->assertUnprocessable();
        $plan = $response->json('profiles.lightweight');
        $this->assertTrue(ResourcePlans::valid($plan));
        $total = ResourcePlans::reservationTotal($plan, ['development' => 'provisioning']);
        $this->assertSame(1600, $total['cpu_millis']);
        $this->assertSame(2816, $total['memory_mb']);
        $this->assertSame(ResourcePlans::profiles()['lightweight'], $plan);
        foreach ([
            $this->capacity(59, 2048),
            $this->capacity(2000, 95),
            array_replace($this->capacity(2000, 2048), ['site_limit' => 0, 'sites_remaining' => 0]),
            array_replace($this->capacity(2000, 2048), ['configured' => false]),
        ] as $blocked) {
            $capacity = $blocked;
            $response = $this->getJson(route('workers.capacity', $worker))->assertUnprocessable();
            $this->assertSame(ResourcePlans::profiles(), $response->json()['profiles']);
        }
    }

    /**
     * Fit named sizes to the selected worker without increasing an advertised override.
     *
     * @return void
     */
    public function test_worker_sized_profiles_respect_capacity_and_worker_overrides(): void
    {
        foreach ([$this->capacity(2000, 2048), $this->capacity(1000, 1536)] as $status) {
            $profiles = ResourcePlans::fittingProfiles($status, ['development' => 'provisioning']);
            $previous = null;
            foreach ($profiles as $plan) {
                $this->assertTrue(ResourcePlans::valid($plan));
                $total = ResourcePlans::reservationTotal($plan, ['development' => 'provisioning']);
                $this->assertLessThanOrEqual($status['remaining']['cpu_millis'], $total['cpu_millis']);
                $this->assertLessThanOrEqual($status['remaining']['memory_mb'], $total['memory_mb']);
                foreach ($plan['development'] as $service => $limits) {
                    if ($service !== 'disk_mb') {
                        if ($limits['memory_mb'] >= 64) {
                            $this->assertSame(0, $limits['memory_mb'] % 64);
                        }
                        if ($previous !== null) {
                            $this->assertGreaterThanOrEqual($previous[$service]['cpu_millis'], $limits['cpu_millis']);
                            $this->assertGreaterThanOrEqual($previous[$service]['memory_mb'], $limits['memory_mb']);
                        }
                    }
                }
                $previous = $plan['development'];
            }
        }
        foreach ([$this->capacity(5000, 5632), $this->capacity(3000, 5120)] as $worker) {
            $profiles = ResourcePlans::fittingProfiles($worker, ['development' => 'ready', 'staging' => 'ready', 'production' => 'ready']);
            $total = ResourcePlans::reservationTotal($profiles['lightweight'], ['development' => 'ready', 'staging' => 'ready', 'production' => 'ready']);
            $this->assertLessThanOrEqual($worker['remaining']['memory_mb'], $total['memory_mb']);
            $this->assertLessThanOrEqual($worker['remaining']['cpu_millis'], $total['cpu_millis']);
        }
    }

    /**
     * Fit advertised sizes without exceeding guarantee or sequential restore capacity.
     *
     * @return void
     */
    public function test_fitted_overrides_remain_ordered_for_guarantees_and_stopped_restores(): void
    {
        $status = $this->capacity(1500, 3000);
        $status['size_profiles'] = ['expanded' => ResourcePlans::profiles()['expanded']];
        $states = ['development' => 'stopped', 'staging' => 'stopped', 'production' => 'ready'];
        foreach ([false, true] as $restoreStopped) {
            $profiles = ResourcePlans::fittingProfiles($status, $states, $restoreStopped);
            $previous = null;
            foreach ($profiles as $plan) {
                $this->assertTrue(ResourcePlans::valid($plan));
                $total = ResourcePlans::reservationTotal($plan, $states, $restoreStopped);
                $this->assertLessThanOrEqual(1500, $total['cpu_millis']);
                $this->assertLessThanOrEqual(3000, $total['memory_mb']);
                if ($previous !== null) {
                    foreach (ResourcePlans::ENVIRONMENTS as $environment) {
                        foreach ($plan[$environment] as $service => $limits) {
                            if ($service !== 'disk_mb') {
                                foreach (['cpu_millis', 'memory_mb'] as $unit) {
                                    $this->assertGreaterThanOrEqual($previous[$environment][$service][$unit], $limits[$unit]);
                                }
                            }
                        }
                    }
                }
                $previous = $plan;
            }
            $this->assertNotSame($status['size_profiles']['expanded'], $profiles['expanded']);
        }
    }

    /**
     * Accept advertised overrides only after validating their complete worker response.
     *
     * @return void
     */
    public function test_worker_preview_uses_capacity_not_worker_sizes(): void
    {
        $worker = $this->worker();
        $status = $this->capacity(5000, 5632);
        $override = ResourcePlans::profiles()['lightweight'];
        $override['development']['app']['memory_mb'] = 320;
        $status['size_profiles'] = ['lightweight' => $override];
        Http::fake(['*/v1/worker' => function () use (&$status) {
            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $status]);
        }]);
        $this->getJson(route('workers.capacity', $worker))->assertOk()->assertJsonPath('profiles.lightweight', ResourcePlans::profiles()['lightweight']);
        $status['size_profiles']['lightweight']['development']['disk_mb'] = 1;
        $this->getJson(route('workers.capacity', $worker))->assertOk()
            ->assertJsonMissingPath('capacity.size_profiles');
    }

    /**
     * Accept only a valid environment count when the worker reports one.
     *
     * @return void
     */
    public function test_worker_rejects_invalid_environment_counts(): void
    {
        $worker = $this->worker();
        $status = $this->capacity(5000, 5632);
        Http::fake(['*/v1/worker' => function () use (&$status) {
            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $status]);
        }]);
        $status['environments_registered'] = 1;
        $status['hostname'] = 'worker.example';
        $this->getJson(route('workers.capacity', $worker))->assertOk()->assertJsonPath('capacity.environments_registered', 1);
        foreach ([-1, '1'] as $invalid) {
            $status['environments_registered'] = $invalid;
            $this->getJson(route('workers.capacity', $worker))->assertUnprocessable();
        }

        $status['environments_registered'] = 1;
        $status['hostname'] = "worker\nname";
        $this->getJson(route('workers.capacity', $worker))->assertUnprocessable();
        $status['hostname'] = 'worker.example';
        foreach ([['cpu_millis' => -1, 'memory_mb' => 64], ['cpu_millis' => '100', 'memory_mb' => 64], null] as $invalid) {
            $status['new_environment_overhead'] = $invalid;
            $this->getJson(route('workers.capacity', $worker))->assertUnprocessable();
        }
    }

    /**
     * Plan moves from installed allocations rather than stale future placeholders.
     *
     * @return void
     */
    public function test_site_plan_uses_confirmed_environment_allocations(): void
    {
        $plan = ResourcePlans::profiles()['standard'];
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'resource_plan' => $plan]);
        $site->environments()->create(['name' => 'development', 'status' => 'ready',
            'resource_allocation' => $plan['development'], 'worker_site_slug' => 'example']);
        $staging = ResourcePlans::profiles()['lightweight']['staging'];
        $site->environments()->create(['name' => 'staging', 'status' => 'ready', 'resource_allocation' => $staging]);
        $this->assertSame($staging, ResourcePlans::forSite($site->fresh())['staging']);
    }

    /**
     * Require an explicit preset opt-in and preserve custom worker sizes exactly.
     *
     * @return void
     */
    public function test_sizes_are_configured_by_the_portal(): void
    {
        $sizes = EnvironmentSizes::defaults();
        $sizes['development'][0]['memory_mb'] = 3200;
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->environment_sizes = $sizes;
        $settings->saveOrFail();
        $custom = EnvironmentSizes::allocation($sizes['development'][0], 'development');
        EnvironmentSizes::assertAvailable($custom, 'development');
        $custom['app']['memory_mb']++;
        $this->expectException(ValidationException::class);
        EnvironmentSizes::assertAvailable($custom, 'development');
    }

    /**
     * Reject a forged size and reject a valid minimum that does not fit.
     *
     * @return void
     */
    public function test_creation_requires_an_advertised_size_with_sufficient_capacity(): void
    {
        $worker = $this->worker();
        $status = $this->capacity(100000, 100000);
        $status['size_presets'] = 'recommended';
        Http::fake(['*/v1/worker' => function () use (&$status) {
            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $status]);
        }]);
        $plan = ResourcePlans::profiles()['lightweight'];
        $plan['development']['app']['memory_mb']--;
        $this->postJson($this->storeUrl($worker), $this->input($worker, $plan))->assertUnprocessable()->assertJsonValidationErrors('resources');
        $plan = ResourcePlans::profiles()['lightweight'];
        $status['remaining']['memory_mb'] = 1;
        $this->postJson($this->storeUrl($worker), $this->input($worker, $plan))->assertUnprocessable()->assertJsonValidationErrors('resources');
        $this->assertSame(0, Site::count());
    }

    /**
     * Prevent creating new guaranteed sites while keeping legacy guarantees intact.
     *
     * @return void
     */
    public function test_new_site_cannot_reserve_future_environments(): void
    {
        $worker = $this->worker();
        $input = $this->input($worker, ResourcePlans::profiles()['lightweight']);
        $input['reserve_all_environments'] = true;
        $this->postJson($this->storeUrl($worker), $input)->assertUnprocessable()->assertJsonValidationErrors('reserve_all_environments');
        $this->assertSame(0, Site::count());
    }

    /**
     * Reject unauthorized workers before making any outbound request.
     *
     * @return void
     */
    public function test_organization_preview_requires_an_assigned_worker(): void
    {
        $worker = $this->worker();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $this->fakeWorkerCapacity();
        $this->getJson(route('organizations.sites.workers.capacity', [$organization->id, $worker->id]))->assertNotFound();
        Http::assertNothingSent();
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->getJson(route('organizations.sites.workers.capacity', [$organization->id, $worker->id]))->assertOk();
    }

    /**
     * Authorize and inspect the requested worker when its ID differs from the organization ID.
     *
     * @return void
     */
    public function test_organization_preview_uses_the_selected_worker(): void
    {
        $other = $this->worker();
        $selected = WorkerConnection::create(['name' => 'Selected', 'url' => 'https://selected.example', 'token' => str_repeat('s', 32)]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $organization->workerAssignments()->create(['worker_connection_id' => $other->id]);
        $full = array_replace($this->capacity(1250, 3328), ['site_limit' => 1, 'sites_reserved' => 1, 'sites_remaining' => 0]);
        $available = array_replace($this->capacity(3000, 5120), ['site_limit' => 1, 'sites_reserved' => 0, 'sites_remaining' => 1]);
        Http::fake([
            'https://worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $full]),
            'https://selected.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $available]),
        ]);
        $path = route('organizations.sites.workers.capacity', [$organization->id, $selected->id]);
        $this->getJson($path)->assertNotFound();
        Http::assertNothingSent();

        $organization->workerAssignments()->create(['worker_connection_id' => $selected->id]);
        $this->getJson($path)->assertOk()->assertJsonMissingPath('capacity.sites_remaining')
            ->assertJsonPath('capacity.remaining.cpu_millis', 3000);
        Http::assertSent(fn ($request) => $request->url() === 'https://selected.example/v1/worker');
        Http::assertNotSent(fn ($request) => $request->url() === 'https://worker.example/v1/worker');
    }

    /**
     * Preserve a submitted complete plan and require the worker to confirm funding.
     *
     * @return void
     */
    public function test_creation_transports_and_persists_the_complete_json_plan(): void
    {
        $worker = $this->worker();
        $plan = ResourcePlans::profiles()['lightweight'];
        $this->fakeWorkerCapacity();
        Http::fake(['*/v1/sites' => fn ($request) => Http::response([
            'application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'https://example-development.example.test',
            'status' => 'provisioning', 'environment' => 'development', 'resources' => $request['resources'],
        ], 202)]);
        $this->postJson($this->storeUrl($worker), $this->input($worker, $plan))->assertAccepted()->assertSessionHasNoErrors();
        $site = Site::firstOrFail();
        $this->assertSame($plan, $site->resource_plan);
        $this->assertSame($plan['development'], $site->rootEnvironment->resource_allocation);
        $this->assertNull($site->rootEnvironment->size_snapshot['id']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['resources'] === $plan['development']
            && ! array_key_exists('resource_plan', $request->data()) && ! array_key_exists('reserve_all_environments', $request->data()));
    }

    /**
     * Permit an advertised custom size below the automatic recommendation.
     *
     * @return void
     */
    public function test_custom_limits_can_create_a_site_when_the_automatic_recommendation_does_not_fit(): void
    {
        $worker = $this->worker();
        $capacity = $this->capacity(2000, 2048);
        $sizes = EnvironmentSizes::defaults();
        $sizes['development'][0]['cpu_millis'] = 350;
        $sizes['development'][0]['memory_mb'] = 896;
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->environment_sizes = $sizes;
        $settings->saveOrFail();
        $plan = $this->standardPlan();
        $plan['development'] = EnvironmentSizes::allocation($sizes['development'][0], 'development');
        Http::fake([
            '*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity]),
            '*/v1/sites' => fn ($request) => Http::response([
                'application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'https://example-development.example.test',
                'status' => 'provisioning', 'environment' => 'development', 'resources' => $request['resources'],
            ], 202),
        ]);
        $this->getJson(route('workers.capacity', $worker))->assertUnprocessable()->assertJsonMissingPath('suggested_plan');
        $this->postJson($this->storeUrl($worker), $this->input($worker, $plan))->assertAccepted()->assertSessionHasNoErrors();
        $this->assertSame($plan, Site::firstOrFail()->resource_plan);
    }

    /**
     * Recheck server capacity so a stale browser preview cannot overcommit resources.
     *
     * @return void
     */
    public function test_creation_rejects_a_stale_plan_before_creating_a_reservation(): void
    {
        $worker = $this->worker();
        $plan = ResourcePlans::profiles()['lightweight'];
        $cost = ResourcePlans::total([$plan['development']]);
        $capacity = $this->capacity($cost['cpu_millis'] - 1, $cost['memory_mb']);
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $this->postJson($this->storeUrl($worker), $this->input($worker, $plan))->assertUnprocessable()->assertJsonValidationErrors('resources');
        $this->assertDatabaseCount('sites', 0);
        Http::assertSentCount(1);
    }

    /**
     * The creation form exposes a complete plan, with no network calls during rendering.
     *
     * @return void
     */
    public function test_forms_render_all_environment_allowances_and_worker_scoped_endpoints(): void
    {
        $worker = $this->worker();
        $this->storeUrl($worker);
        config(['aeris-copy.forms.sites.resource-plan.capacity-adjusted' => 'Customized capacity suggestion.']);
        Http::fake();
        foreach ([route('organizations.sites.create', Organization::where('slug', 'site-owner')->firstOrFail())] as $url) {
            $this->get($url)->assertOk()->assertSee('Choose an environment size')
                ->assertDontSee('type="range"', false)
                ->assertDontSee('>Refresh capacity</button>', false)
                ->assertDontSee('Why automatic sizing was unavailable')
                ->assertSee('Basic')->assertSee('Standard')->assertSee('Advanced')
                ->assertSee('Customized capacity suggestion.')
                ->assertSee('name="resource_plan"', false)->assertDontSee('plan.production.app.memory_mb', false)
                ->assertSee('!resourceReady', false)->assertDontSee('name="resource_app_memory_mb"', false);
        }
        Http::assertNothingSent();
    }

    /**
     * Require valid plans and explicitly supported worker capability.
     *
     * @return void
     */
    public function test_incomplete_plans_and_workers_without_reservation_support_fail_closed(): void
    {
        $worker = $this->worker();
        $plan = $this->standardPlan();
        unset($plan['staging']);
        Http::fake();
        $this->postJson($this->storeUrl($worker), $this->input($worker, $plan))->assertUnprocessable()->assertJsonValidationErrors('resources');
        Http::assertNothingSent();
        $capacity = $this->workerCapacity();
        unset($capacity['hybrid_reservations']);
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $this->getJson(route('workers.capacity', $worker))->assertUnprocessable()->assertJsonValidationErrors('worker');
        $this->assertDatabaseCount('sites', 0);
    }

    /**
     * Charge only the initial environment unless all-environment guarantees are selected.
     *
     * @return void
     */
    public function test_initial_production_fits_without_funding_future_environments(): void
    {
        $worker = $this->worker();
        $capacity = $this->capacity(2000, 2048);
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $preview = $this->getJson(route('workers.capacity', $worker).'?environment=production')->assertOk();
        $this->assertSame($this->standardPlan(), $preview->json('suggested_plan'));
        $this->getJson(route('workers.capacity', $worker).'?environment=production&reserve_all_environments=1')->assertUnprocessable();
        $this->assertDatabaseCount('sites', 0);
    }

    /**
     * Protect production, keep disk, and budget sequential stopped-environment restores.
     *
     * @return void
     */
    public function test_hybrid_cost_retains_stopped_environment_reservations(): void
    {
        $plan = $this->standardPlan();
        foreach ($plan as &$allocation) {
            $allocation['disk_mb'] = 100;
        }
        unset($allocation);
        $states = ['development' => 'stopped', 'staging' => 'stopped', 'production' => 'stopped'];
        $this->assertSame(['cpu_millis' => 6750, 'memory_mb' => 7168, 'disk_mb' => 300], ResourcePlans::reservationTotal($plan, $states));
        $this->assertSame(['cpu_millis' => 9500, 'memory_mb' => 10240, 'disk_mb' => 300], ResourcePlans::reservationTotal($plan, $states, true));
        $this->assertSame(['cpu_millis' => 2750, 'memory_mb' => 3072, 'disk_mb' => 100], ResourcePlans::reservationTotal($plan, ['development' => 'failed']));
        $this->assertSame(['cpu_millis' => 2000, 'memory_mb' => 2048, 'disk_mb' => 100], ResourcePlans::reservationTotal($plan, ['production' => 'stopped']));
    }

    /**
     * Build an authenticated worker without real credentials.
     *
     * @return WorkerConnection Isolated worker fixture.
     */
    private function worker(): WorkerConnection
    {
        return WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
    }

    /**
     * Assign the worker to a routed site owner and return its creation endpoint.
     *
     * @param  WorkerConnection  $worker  Destination worker.
     * @return string Organization site creation URL.
     */
    private function storeUrl(WorkerConnection $worker): string
    {
        $organization = Organization::firstOrCreate(['slug' => 'site-owner'], ['name' => 'Site owner']);
        $organization->workerAssignments()->firstOrCreate(['worker_connection_id' => $worker->id]);
        $this->fakeCloudflareSiteRouting();

        return route('organizations.sites.store', $organization);
    }

    /**
     * Specify a fresh empty worker's placement budget.
     *
     * @param  int  $cpu  Site CPU budget in millicores.
     * @param  int  $memory  Site memory budget in MiB.
     * @return array<string, mixed> Capacity fixture.
     */
    private function capacity(int $cpu, int $memory): array
    {
        return array_replace($this->workerCapacity(), [
            'budget' => ['cpu_millis' => $cpu, 'memory_mb' => $memory],
            'remaining' => ['cpu_millis' => $cpu, 'memory_mb' => $memory],
        ]);
    }

    /**
     * Build the preferred complete site reservation.
     *
     * @return array<string, array<string, mixed>> Standard plan.
     */
    private function standardPlan(): array
    {
        return ResourcePlans::profiles()['standard'];
    }

    /**
     * Submit the same JSON transport used by the Livewire form.
     *
     * @param  WorkerConnection  $worker  Authorized destination.
     * @param  array<string, mixed>  $plan  Complete proposed reservation.
     * @return array<string, mixed> Creation input.
     */
    private function input(WorkerConnection $worker, array $plan): array
    {
        return ['slug' => 'example', 'title' => 'Example', 'worker_connection_id' => $worker->id, 'auto_port' => '1',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'password' => 'example-password',
            'password_confirmation' => 'example-password', 'resource_plan' => json_encode($plan, JSON_THROW_ON_ERROR)];
    }
}
