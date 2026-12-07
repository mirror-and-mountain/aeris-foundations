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
    public function test_default_sizes_allocate_wordpress_resources_for_every_environment(): void
    {
        $catalog = EnvironmentSizes::defaults();
        foreach (ResourcePlans::ENVIRONMENTS as $environment) {
            foreach ([['cpu_millis' => 250, 'memory_mb' => 512],
                ['cpu_millis' => 500, 'memory_mb' => 768],
                ['cpu_millis' => 1000, 'memory_mb' => 1536]] as $index => $expected) {
                $this->assertSame($expected, EnvironmentSizes::allocation($catalog[$environment][$index], $environment)['wordpress']);
            }
        }
    }

    /**
     * Reject a size smaller than the worker's per-service minimum.
     *
     * @return void
     */
    public function test_catalog_rejects_sizes_below_service_minimums(): void
    {
        $sizes = EnvironmentSizes::defaults();
        $sizes['development'][0]['cpu_millis'] = 69;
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
        WorkerConnection::create(['name' => 'East', 'url' => 'https://worker.example', 'token' => str_repeat('x', 32), 'resource_status' => $capacity]);
        $this->get(route('infrastructure.sizes'))->assertOk()->assertSee('Required headroom')->assertSee('800m / 1600 MiB')
            ->assertSee('Configured site allowance')->assertSee('Estimated environments');
        $allocation = EnvironmentSizes::allocation(EnvironmentSizes::defaults()['development'][0], 'development');
        $environment = new SiteEnvironment(['name' => 'development', 'resource_allocation' => $allocation,
            'size_snapshot' => ['name' => 'Basic', 'allocation' => $allocation]]);
        $this->assertSame('Basic', $environment->sizeLabel());
        $allocation['wordpress']['memory_mb']++;
        $environment->resource_allocation = $allocation;
        $this->assertSame('Custom or unrecorded', $environment->sizeLabel());
    }
}
