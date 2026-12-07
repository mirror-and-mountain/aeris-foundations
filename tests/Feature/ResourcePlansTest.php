<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\Site;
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
        config(['services.aeris_worker.local_portal_enabled' => true, 'aeris.organizations_enabled' => true]);
        Http::preventStrayRequests();
    }

    /**
     * Keep named profiles valid and consistent between site and environment editors.
     *
     * @return void
     */
    public function test_profiles_have_fixed_complete_reservations_and_reuse_recommendation_floors(): void
    {
        $profiles = ResourcePlans::profiles();
        foreach (['lightweight' => [1225, 4544], 'standard' => [6500, 6656], 'expanded' => [13000, 13312]] as $name => [$cpu, $memory]) {
            $this->assertTrue(ResourcePlans::valid($profiles[$name]));
            $this->assertSame(['cpu_millis' => $cpu, 'memory_mb' => $memory, 'disk_mb' => 0], ResourcePlans::total($profiles[$name]));
            foreach (ResourcePlans::ENVIRONMENTS as $environment) {
                $this->assertSame(ResourceAllocations::profiles($environment)[$name], $profiles[$name][$environment]);
            }
        }
        $this->assertSame($profiles['lightweight'], ResourcePlans::suggest($profiles['standard'], $this->capacity(1225, 4544)));
        $source = $profiles['lightweight'];
        $source['development']['wordpress']['memory_mb'] = 128;
        $this->assertSame($source, ResourcePlans::suggest($source, $this->capacity(1225, 4544)));
    }

    /**
     * Permit smaller reviewed moves without bypassing absolute minima or site slots.
     *
     * @return void
     */
    public function test_fit_to_worker_keeps_absolute_minimums_and_independent_hard_blocks(): void
    {
        $plan = $this->standardPlan();
        $minimum = ResourcePlans::suggest($plan, $this->capacity(150, 240), true);
        $this->assertTrue(ResourcePlans::valid($minimum));
        $this->assertSame(['cpu_millis' => 150, 'memory_mb' => 240, 'disk_mb' => 0], ResourcePlans::total($minimum));
        foreach ([
            $this->capacity(149, 10000),
            $this->capacity(10000, 239),
            array_replace($this->capacity(10000, 10000), ['sites_remaining' => 0]),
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
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);

        $response = $this->getJson(route('workers.capacity', $worker))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $plan = $response->json('suggested_plan');
        $this->assertTrue(ResourcePlans::valid($plan));
        $total = ResourcePlans::reservationTotal($plan, ['development' => 'provisioning']);
        $this->assertLessThanOrEqual(2500, $total['cpu_millis']);
        $this->assertLessThanOrEqual(5120, $total['memory_mb']);
        $this->assertGreaterThanOrEqual(512, $plan['development']['setup']['memory_mb']);
        $this->assertGreaterThanOrEqual(256, $plan['production']['database']['memory_mb']);
        $this->assertGreaterThan(0, $plan['staging']['wordpress']['memory_mb']);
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
        $capacity = $this->capacity(575, 2368);
        Http::fake(['*/v1/worker' => function () use (&$capacity) {
            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity]);
        }]);
        $plan = $this->getJson(route('workers.capacity', $worker))->assertOk()->json('suggested_plan');
        $this->assertSame(['cpu_millis' => 575, 'memory_mb' => 2368, 'disk_mb' => 0], ResourcePlans::reservationTotal($plan, ['development' => 'provisioning']));
        foreach ([$this->capacity(574, 2368), $this->capacity(575, 2367),
            array_replace($this->capacity(10000, 10000), ['site_limit' => 1, 'sites_reserved' => 1, 'sites_remaining' => 0])] as $blocked) {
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
        $this->assertSame(575, $total['cpu_millis']);
        $this->assertSame(2368, $total['memory_mb']);
        $this->assertSame(ResourcePlans::profiles()['lightweight'], $plan);
        foreach ([
            $this->capacity(69, 2048),
            $this->capacity(2000, 111),
            array_replace($this->capacity(2000, 2048), ['site_limit' => 0, 'sites_remaining' => 0]),
            array_replace($this->capacity(2000, 2048), ['configured' => false]),
        ] as $blocked) {
            $capacity = $blocked;
            $response = $this->getJson(route('workers.capacity', $worker))->assertUnprocessable();
            $this->assertSame([], $response->json()['profiles']);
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
        $override = ResourcePlans::profiles()['lightweight'];
        $override['development']['wordpress']['memory_mb'] = 320;
        $status = $this->capacity(10000, 15000);
        $status['size_profiles'] = ['lightweight' => $override];
        $this->assertTrue(ResourcePlans::validProfileOverrides($status['size_profiles']));
        $profiles = ResourcePlans::fittingProfiles($status, ['development' => 'ready']);
        $this->assertSame($override, $profiles['lightweight']);
        $this->assertGreaterThanOrEqual(320, $profiles['standard']['development']['wordpress']['memory_mb']);
        $status['size_profiles']['expanded'] = ResourcePlans::profiles()['lightweight'];
        $this->assertFalse(ResourcePlans::validProfileOverrides($status['size_profiles']));
        $this->expectException(ValidationException::class);
        ResourcePlans::fittingProfiles($status, ['development' => 'ready']);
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
        foreach ([[false, true], [true, false]] as [$restoreStopped, $reserveAll]) {
            $profiles = ResourcePlans::fittingProfiles($status, $states, $restoreStopped, $reserveAll);
            $previous = null;
            foreach ($profiles as $plan) {
                $this->assertTrue(ResourcePlans::valid($plan));
                $total = ResourcePlans::reservationTotal($plan, $states, $restoreStopped, $reserveAll);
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
    public function test_worker_preview_uses_valid_advertised_overrides_and_rejects_invalid_ones(): void
    {
        $worker = $this->worker();
        $status = $this->capacity(5000, 5632);
        $override = ResourcePlans::profiles()['lightweight'];
        $override['development']['wordpress']['memory_mb'] = 320;
        $status['size_profiles'] = ['lightweight' => $override];
        Http::fake(['*/v1/worker' => function () use (&$status) {
            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $status]);
        }]);
        $this->getJson(route('workers.capacity', $worker))->assertOk()->assertJsonPath('profiles.lightweight', $override);
        $status['size_profiles']['lightweight']['development']['disk_mb'] = 1;
        $this->getJson(route('workers.capacity', $worker))->assertUnprocessable()
            ->assertJsonMissingPath('profiles');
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
        foreach ([-1, '1', 0] as $invalid) {
            $status['sites_reserved'] = 1;
            $status['sites_remaining'] = $status['site_limit'] - 1;
            $status['environments_registered'] = $invalid;
            $this->getJson(route('workers.capacity', $worker))->assertUnprocessable();
        }
        $status['environments_registered'] = 1;
        $status['hostname'] = "worker\nname";
        $this->getJson(route('workers.capacity', $worker))->assertUnprocessable();
    }

    /**
     * Require an explicit preset opt-in and preserve custom worker sizes exactly.
     *
     * @return void
     */
    public function test_worker_sizes_require_configuration_and_preserve_custom_values(): void
    {
        $status = $this->capacity(5000, 5632);
        $this->assertSame([], ResourcePlans::advertisedProfiles($status));
        $custom = ResourcePlans::profiles()['lightweight'];
        $custom['development']['wordpress']['memory_mb'] = 320;
        $status['size_profiles'] = ['lightweight' => $custom];
        $this->assertSame(['lightweight' => $custom], ResourcePlans::advertisedProfiles($status));
        $status['size_presets'] = 'recommended';
        $this->assertSame($custom, ResourcePlans::advertisedProfiles($status)['lightweight']);
        $this->assertSame(ResourcePlans::profiles()['standard'], ResourcePlans::advertisedProfiles($status)['standard']);
        $status['size_profiles']['lightweight']['development']['wordpress']['memory_mb'] = 1024;
        $this->expectException(ValidationException::class);
        ResourcePlans::advertisedProfiles($status);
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
        $plan['development']['wordpress']['memory_mb']--;
        $this->postJson(route('sites.store'), $this->input($worker, $plan))->assertUnprocessable()->assertJsonValidationErrors('resources');
        $plan = ResourcePlans::profiles()['lightweight'];
        $status['remaining']['memory_mb'] = 1;
        $this->postJson(route('sites.store'), $this->input($worker, $plan))->assertUnprocessable()->assertJsonValidationErrors('resources');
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
        $this->postJson(route('sites.store'), $input)->assertUnprocessable()->assertJsonValidationErrors('reserve_all_environments');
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
        $this->getJson($path)->assertOk()->assertJsonPath('capacity.sites_remaining', 1)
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
            'slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'http://localhost:45678',
            'status' => 'provisioning', 'environment' => 'development', 'resources' => $request['resources'],
            'resource_plan' => $request['resource_plan'],
            'reserve_all_environments' => $request['reserve_all_environments'],
        ], 202)]);
        $this->postJson(route('sites.store'), $this->input($worker, $plan))->assertRedirect()->assertSessionHasNoErrors();
        $site = Site::firstOrFail();
        $this->assertSame($plan, $site->resource_plan);
        $this->assertSame($plan['development'], $site->rootEnvironment->resource_allocation);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['resource_plan'] === $plan);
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
        $plan = $this->standardPlan();
        foreach ($plan as &$allocation) {
            foreach ($allocation as $service => &$limits) {
                if ($service !== 'disk_mb' && $limits['cpu_millis'] > 0) {
                    $limits = ['cpu_millis' => 50, 'memory_mb' => 128];
                }
            }
        }
        unset($allocation, $limits);
        $capacity['size_profiles'] = ['lightweight' => $plan];
        Http::fake([
            '*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity]),
            '*/v1/sites' => fn ($request) => Http::response([
                'slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'http://localhost:45678',
                'status' => 'provisioning', 'environment' => 'development', 'resources' => $request['resources'],
                'resource_plan' => $request['resource_plan'],
                'reserve_all_environments' => $request['reserve_all_environments'],
            ], 202),
        ]);
        $this->getJson(route('workers.capacity', $worker))->assertUnprocessable()->assertJsonMissingPath('suggested_plan');
        $this->postJson(route('sites.store'), $this->input($worker, $plan))->assertRedirect()->assertSessionHasNoErrors();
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
        $plan = ResourcePlans::suggest($this->standardPlan(), $this->capacity(2500, 5120));
        $cost = ResourcePlans::total([$plan['development']]);
        $capacity = $this->capacity($cost['cpu_millis'] - 1, $cost['memory_mb']);
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $this->postJson(route('sites.store'), $this->input($worker, $plan))->assertUnprocessable()->assertJsonValidationErrors('resources');
        $this->assertDatabaseCount('sites', 0);
        Http::assertSentCount(1);
    }

    /**
     * Both creation forms expose a complete plan, with no network calls during rendering.
     *
     * @return void
     */
    public function test_forms_render_all_environment_allowances_and_worker_scoped_endpoints(): void
    {
        $worker = $this->worker();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        config(['aeris-copy.forms.sites.resource-plan.capacity-adjusted' => 'Customized capacity suggestion.']);
        Http::fake();
        foreach ([route('sites.create'), route('organizations.sites.create', $organization)] as $url) {
            $this->get($url)->assertOk()->assertSee('Choose an environment size')
                ->assertDontSee('type="range"', false)
                ->assertDontSee('>Refresh capacity</button>', false)
                ->assertDontSee('Why automatic sizing was unavailable')
                ->assertSee('Basic')->assertSee('Standard')->assertSee('Advanced')
                ->assertSee('Customized capacity suggestion.')
                ->assertSee('name="resource_plan"', false)->assertDontSee('plan.production.wordpress.memory_mb', false)
                ->assertSee('!resourceReady', false)->assertDontSee('name="resource_wordpress_memory_mb"', false);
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
        $this->postJson(route('sites.store'), $this->input($worker, $plan))->assertUnprocessable()->assertJsonValidationErrors('resources');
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
    public function test_hybrid_cost_releases_only_confirmed_nonproduction_stops(): void
    {
        $plan = $this->standardPlan();
        foreach ($plan as &$allocation) {
            $allocation['disk_mb'] = 100;
        }
        unset($allocation);
        $states = ['development' => 'stopped', 'staging' => 'stopped', 'production' => 'stopped'];
        $this->assertSame(['cpu_millis' => 1750, 'memory_mb' => 1792, 'disk_mb' => 300], ResourcePlans::reservationTotal($plan, $states));
        $this->assertSame(['cpu_millis' => 4750, 'memory_mb' => 4864, 'disk_mb' => 300], ResourcePlans::reservationTotal($plan, $states, true));
        $this->assertSame(ResourcePlans::total($plan), ResourcePlans::reservationTotal($plan, $states, reserveAll: true));
        $this->assertSame(['cpu_millis' => 3000, 'memory_mb' => 3072, 'disk_mb' => 100], ResourcePlans::reservationTotal($plan, ['development' => 'failed']));
        $this->assertSame(['cpu_millis' => 1750, 'memory_mb' => 1792, 'disk_mb' => 100], ResourcePlans::reservationTotal($plan, ['production' => 'stopped']));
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
        return ResourcePlans::fromAllocation(ResourceAllocations::defaults('development'), 'development');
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
