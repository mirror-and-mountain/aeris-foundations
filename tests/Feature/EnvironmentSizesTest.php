<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class EnvironmentSizesTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Verify the default catalog and arbitrary totals produce valid exact allocations.
     *
     * @return void
     */
    public function test_defaults_and_odd_totals_allocate_exactly(): void
    {
        $catalog = EnvironmentSizes::validate(EnvironmentSizes::defaults());
        foreach (ResourcePlans::ENVIRONMENTS as $environment) {
            $this->assertSame(['Basic', 'Standard', 'Advanced'], array_column($catalog[$environment], 'name'));
            foreach ([$catalog[$environment][0], [
                'cpu_millis' => 1001, 'memory_mb' => 2003, 'disk_mb' => 123,
            ]] as $size) {
                $allocation = EnvironmentSizes::allocation($size, $environment);
                $this->assertTrue(ResourceAllocations::valid($allocation, $environment));
                $this->assertSame($size['cpu_millis'], array_sum(array_column($allocation, 'cpu_millis')));
                $this->assertSame($size['memory_mb'], array_sum(array_column($allocation, 'memory_mb')));
                $this->assertSame($size['disk_mb'], $allocation['disk_mb']);
            }
        }
    }

    /**
     * Provision each default tier with its intended WordPress container limit.
     *
     * @return void
     */
    public function test_default_sizes_allocate_application_resources_for_every_environment(): void
    {
        $catalog = EnvironmentSizes::defaults();
        foreach (ResourcePlans::ENVIRONMENTS as $environment) {
            foreach ([['cpu_millis' => 500, 'memory_mb' => 512],
                ['cpu_millis' => 750, 'memory_mb' => 768],
                ['cpu_millis' => 1500, 'memory_mb' => 1536]] as $index => $expected) {
                $this->assertSame($expected, EnvironmentSizes::allocation($catalog[$environment][$index], $environment)['app']);
            }
        }
    }

    /**
     * Keep catalog totals aligned with the documented per-environment recommendations.
     *
     * @return void
     */
    public function test_default_size_totals_match_recommended_tiers(): void
    {
        $catalog = EnvironmentSizes::defaults();
        $totals = [
            'production' => [[1100, 1792], [2000, 2048], [4000, 4096]],
            'staging' => [[1100, 1792], [2000, 2048], [4000, 4096]],
            'development' => [[1600, 2816], [2750, 3072], [5500, 6144]],
        ];
        foreach ($totals as $environment => $sizes) {
            foreach ($sizes as $index => [$cpu, $memory]) {
                $this->assertSame([$cpu, $memory], [
                    $catalog[$environment][$index]['cpu_millis'], $catalog[$environment][$index]['memory_mb'],
                ]);
                $this->assertSame([$cpu, $memory], array_values(array_intersect_key(
                    ResourcePlans::total([EnvironmentSizes::allocation($catalog[$environment][$index], $environment)]),
                    array_flip(['cpu_millis', 'memory_mb']),
                )));
            }
        }
    }

    /**
     * Display the calculator and the current catalog under infrastructure.
     *
     * @return void
     */
    public function test_sizing_calculator_uses_current_hosting_sizes(): void
    {
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $catalog = EnvironmentSizes::defaults();
        $catalog['production'][0]['name'] = 'Custom production';
        PortalSetting::current()->forceFill(['id' => 1, 'environment_sizes' => $catalog])->saveOrFail();
        $this->get(route('infrastructure.calculator'))->assertOk()
            ->assertSee('Worker sizing calculator')->assertSee('Custom production')
            ->assertSee('Recommended worker site allowance')->assertSee('Selected environments')
            ->assertSee('aria-describedby="calculator-plans-help"', false);
    }

    /**
     * Keep development SSH suggestions above the previously observed failing limit.
     *
     * @return void
     */
    public function test_basic_development_ssh_suggestion_preserves_operator_overrides(): void
    {
        $catalog = EnvironmentSizes::defaults();
        $this->assertSame(512, EnvironmentSizes::allocation($catalog['development'][0], 'development')['ssh']['memory_mb']);
        $this->assertSame(256, EnvironmentSizes::allocation($catalog['production'][0], 'production')['ssh']['memory_mb']);
        $production = ResourceAllocations::defaults('production');
        $production['ssh']['memory_mb'] = 512;
        $this->assertSame(256, ResourceAllocations::recommendedMinimum($production)['ssh']['memory_mb']);

        $allocation = EnvironmentSizes::allocation($catalog['development'][0], 'development');
        $allocation['ssh']['memory_mb'] = 256;
        $this->assertSame(256, ResourceAllocations::recommendedMinimum($allocation)['ssh']['memory_mb']);
        $previousSize = $catalog['development'][0];
        $previousSize['memory_mb'] -= 256;
        $this->assertSame($allocation, EnvironmentSizes::allocation($previousSize, 'development'));
    }

    /**
     * Reject a size smaller than the worker's per-service minimum.
     *
     * @return void
     */
    public function test_catalog_rejects_sizes_below_service_minimums(): void
    {
        $sizes = EnvironmentSizes::defaults();
        $sizes['development'][0]['cpu_millis'] = 59;
        $this->expectException(ValidationException::class);
        EnvironmentSizes::validate($sizes);
    }

    /**
     * Persist operator edits without changing existing defaults elsewhere.
     *
     * @return void
     */
    public function test_operator_can_update_catalog(): void
    {
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $sizes = EnvironmentSizes::defaults();
        $sizes['staging'][0]['disk_mb'] = 2048;
        $this->put(route('infrastructure.sizes.update'), ['sizes' => $sizes])
            ->assertRedirect(route('infrastructure.sizes'));
        $this->assertSame(2048, PortalSetting::current()->environment_sizes['staging'][0]['disk_mb']);
        $this->get(route('infrastructure.sizes'))->assertOk()->assertSee('Infrastructure')->assertSee('Sizes');
    }

    /**
     * Persist explicit container limits and reject inconsistent advertised totals.
     *
     * @return void
     */
    public function test_custom_container_limits_are_preserved_and_validated(): void
    {
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $sizes = EnvironmentSizes::defaults();
        $size = &$sizes['development'][0];
        $size['allocation'] = EnvironmentSizes::allocation($size, 'development');
        $size['memory_mb'] += 768;
        $size['allocation']['ssh']['memory_mb'] += 768;
        unset($size['allocation']['disk_mb']);
        $this->put(route('infrastructure.sizes.update'), ['sizes' => $sizes])->assertSessionHasNoErrors();
        $saved = PortalSetting::current()->environment_sizes['development'][0];
        $this->assertSame(1280, $saved['allocation']['ssh']['memory_mb']);
        $this->assertSame($saved['allocation'], EnvironmentSizes::allocation($saved, 'development'));
        $this->assertSame($saved['allocation'], EnvironmentSizes::options()['development'][0]['allocation']);
        $this->get(route('infrastructure.sizes'))->assertOk()->assertSee('Configure container limits')
            ->assertSee('[allocation][\' + service + \'][memory_mb]', false);

        $size['memory_mb']++;
        $this->put(route('infrastructure.sizes.update'), ['sizes' => $sizes])
            ->assertSessionHasErrors('sizes.development.0.allocation');
        $this->assertSame(1280, PortalSetting::current()->environment_sizes['development'][0]['allocation']['ssh']['memory_mb']);
    }

    /**
     * Reject missing, mismatched and exhausted hosting sizes.
     *
     * @return void
     */
    public function test_hosting_size_capacity_requires_matching_identity_and_available_slot(): void
    {
        $allocation = EnvironmentSizes::options()['development'][0]['allocation'];
        $status = ['hosting_size_policy' => ['development' => ['basic' => ['max_environments' => 1, 'resources' => $allocation]]],
            'hosting_size_slots_used' => ['development' => ['basic' => 0]]];
        ResourcePlans::assertHostingSizeCapacity($status, 'development', 'basic', $allocation);
        $this->addToAssertionCount(1);
        foreach ([
            ['missing', $allocation, 0],
            [null, $allocation, 0],
            ['basic', array_replace($allocation, ['disk_mb' => 10]), 0],
            ['basic', $allocation, 1],
        ] as [$id, $requested, $used]) {
            $status['hosting_size_slots_used']['development']['basic'] = $used;
            try {
                ResourcePlans::assertHostingSizeCapacity($status, 'development', $id, $requested);
                $this->fail('Invalid or full hosting size was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('resources', $exception->errors());
            }
        }
    }

    /**
     * Size availability includes the destination's per-environment overhead.
     *
     * @return void
     */
    public function test_new_size_availability_includes_worker_service_overhead_and_slots(): void
    {
        $size = EnvironmentSizes::defaults()['development'][0];
        $status = $this->workerCapacity() + ['new_environment_overhead' => ['cpu_millis' => 100, 'memory_mb' => 64]];
        $status['remaining'] = ['cpu_millis' => $size['cpu_millis'] + 100, 'memory_mb' => $size['memory_mb'] + 64];
        $this->assertTrue(EnvironmentSizes::withCapacity('development', $status)[0]['available']);
        $status['remaining']['memory_mb']--;
        $this->assertFalse(EnvironmentSizes::withCapacity('development', $status)[0]['available']);
        $status['remaining']['memory_mb']++;
        $status += ['environment_limit_supported' => true, 'max_environments' => 1, 'environment_slots_used' => 1];
        $this->assertFalse(EnvironmentSizes::withCapacity('development', $status)[0]['available']);
    }

    /**
     * Show recorded host headroom and retain a selected size name across catalog edits.
     *
     * @return void
     */
    public function test_host_headroom_and_size_snapshots_are_distinct_from_current_catalog(): void
    {
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $capacity = $this->workerCapacity();
        $capacity['capacity'] = ['cpu_millis' => 8000, 'memory_mb' => 16000];
        $capacity['overhead'] = ['cpu_millis' => 800, 'memory_mb' => 1600];
        $capacity['new_environment_overhead'] = ['cpu_millis' => 100, 'memory_mb' => 64];
        WorkerConnection::create(['name' => 'East', 'url' => 'https://worker.example', 'token' => str_repeat('x', 32), 'resource_status' => $capacity]);
        $this->get(route('infrastructure.sizes'))->assertOk()->assertSee('Required headroom')->assertSee('800m / 1600 MiB')
            ->assertSee('Configured site allowance')->assertSee('Estimated environments')
            ->assertSee('new_environment_overhead\u0022:{\u0022cpu_millis\u0022:100,\u0022memory_mb\u0022:64', false);
        $allocation = EnvironmentSizes::allocation(EnvironmentSizes::defaults()['development'][0], 'development');
        $environment = new SiteEnvironment(['name' => 'development', 'resource_allocation' => $allocation,
            'size_snapshot' => ['name' => 'Basic', 'allocation' => $allocation]]);
        $this->assertSame('Basic', $environment->sizeLabel());
        $allocation['app']['memory_mb']++;
        $environment->resource_allocation = $allocation;
        $this->assertSame('Custom or unrecorded', $environment->sizeLabel());
    }
}
