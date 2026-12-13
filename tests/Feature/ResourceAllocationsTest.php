<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use Tests\TestCase;

class ResourceAllocationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_certificate_maintenance_blocks_placement_and_edits_before_capacity_requests(): void
    {
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $api = AerisWorker::forConnection($worker);
        $worker->forceFill(['pending_tls_renewal' => ['id' => 'renewal']])->saveOrFail();
        $allocation = ResourceAllocations::defaults('development');
        Http::fake();

        foreach ([
            fn () => ResourceAllocations::check($api, $allocation),
            fn () => ResourceAllocations::checkMany($api, [$allocation, $allocation]),
            fn () => ResourceAllocations::checkEdit($api, $allocation, $allocation),
        ] as $check) {
            try {
                $check();
                $this->fail('Certificate maintenance was ignored.');
            } catch (ValidationException $exception) {
                $this->assertSame([Copy::text('pages.workers.show.identity.paused')], $exception->errors()['worker']);
            }
        }
        Http::assertNothingSent();
    }

    public function test_worker_capacity_and_unsupported_disk_are_checked_before_placement(): void
    {
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $status = ['host_id' => str_repeat('a', 32), 'configured' => true,
            'budget' => ['cpu_millis' => 4000, 'memory_mb' => 4096],
            'reserved' => ['cpu_millis' => 500, 'memory_mb' => 512],
            'remaining' => ['cpu_millis' => 3500, 'memory_mb' => 3584], 'disk_quota_supported' => false,
            'disk_budget_mb' => 0, 'disk_reserved_mb' => 0, 'disk_remaining_mb' => 0];
        Http::fake(['worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $status])]);
        $api = AerisWorker::forConnection($worker);
        $allocation = ResourceAllocations::defaults('development');
        $this->assertSame($status, ResourceAllocations::check($api, $allocation));
        $allocation['disk_mb'] = 1;
        try {
            ResourceAllocations::check($api, $allocation);
            $this->fail('Unsupported disk limit was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('resource_disk_mb', $exception->errors());
        }
        $allocation['disk_mb'] = 0;
        try {
            ResourceAllocations::checkMany($api, [$allocation, $allocation]);
            $this->fail('Over-capacity placement was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('worker', $exception->errors());
        }
    }

    public function test_resource_input_validates_each_service_and_excludes_development_sidecars(): void
    {
        $stage = ResourceAllocations::fromInput(['resource_database_memory_mb' => '1024', 'resource_disk_mb' => '0'], 'staging');
        $this->assertSame(1024, $stage['database']['memory_mb']);
        $this->assertSame(['cpu_millis' => 0, 'memory_mb' => 0], $stage['editor']);
        $this->assertTrue(ResourceAllocations::valid($stage, 'staging'));
        $this->expectException(ValidationException::class);
        ResourceAllocations::fromInput(['resource_database_memory_mb' => '0', 'resource_disk_mb' => '0'], 'staging');
    }

    public function test_disk_quota_budget_is_checked_across_all_placements(): void
    {
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        Http::fake(['worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => [
            'host_id' => str_repeat('a', 32), 'configured' => true,
            'budget' => ['cpu_millis' => 10000, 'memory_mb' => 10000],
            'reserved' => ['cpu_millis' => 0, 'memory_mb' => 0],
            'remaining' => ['cpu_millis' => 10000, 'memory_mb' => 10000],
            'disk_quota_supported' => true, 'disk_budget_mb' => 1000, 'disk_reserved_mb' => 100, 'disk_remaining_mb' => 900,
        ]])]);
        $allocation = ResourceAllocations::defaults('staging');
        $allocation['disk_mb'] = 500;
        $this->expectException(ValidationException::class);
        ResourceAllocations::checkMany(AerisWorker::forConnection($worker), [$allocation, $allocation]);
    }

    public function test_clone_preserves_source_storage_and_common_service_limits(): void
    {
        $source = ResourceAllocations::defaults('development');
        $source['disk_mb'] = 2048;
        $source['database']['memory_mb'] = 900;
        $clone = ResourceAllocations::forClone($source, 'development', 'staging');
        $this->assertSame(2048, $clone['disk_mb']);
        $this->assertSame(900, $clone['database']['memory_mb']);
        $this->assertSame(['cpu_millis' => 0, 'memory_mb' => 0], $clone['editor']);
        $this->expectException(ValidationException::class);
        ResourceAllocations::forClone(null, 'development', 'staging');
    }

    public function test_edit_reuses_previous_reservation_but_rejects_disk_overcommit(): void
    {
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        Http::fake(['worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => [
            'host_id' => str_repeat('a', 32), 'configured' => true,
            'budget' => ['cpu_millis' => 2000, 'memory_mb' => 2048],
            'environment_reservations' => true,
            'reserved' => ['cpu_millis' => 1750, 'memory_mb' => 1792],
            'remaining' => ['cpu_millis' => 250, 'memory_mb' => 256],
            'disk_quota_supported' => true, 'disk_budget_mb' => 1100, 'disk_reserved_mb' => 1000, 'disk_remaining_mb' => 100,
        ]])]);
        $api = AerisWorker::forConnection($worker);
        $old = ResourceAllocations::defaults('staging');
        $old['disk_mb'] = 1000;
        $next = $old;
        $next['wordpress']['cpu_millis'] += 200;
        $next['disk_mb'] = 1100;
        ResourceAllocations::checkEdit($api, $old, $next, ResourcePlans::total([$old]));
        Http::assertSentCount(1);
        $next['disk_mb']++;
        $this->expectException(ValidationException::class);
        ResourceAllocations::checkEdit($api, $old, $next, ResourcePlans::total([$old]));
    }

    public function test_unlimited_disk_must_be_explicit_in_form_input(): void
    {
        $this->expectException(ValidationException::class);
        ResourceAllocations::fromInput([], 'development');
    }

    /**
     * Existing environment forms expose editable limits without duplicate hidden values.
     *
     * @return void
     */
    public function test_resize_form_renders_per_service_controls_for_used_services(): void
    {
        foreach (['development', 'staging'] as $environment) {
            $html = view('aeris::environments.resource-fields', [
                'resourceDefaults' => ResourceAllocations::defaults($environment),
                'resourceProfileName' => $environment,
                'resourceCapacityEndpoint' => '/capacity',
            ])->render();
            $this->assertStringContainsString('type="number"', $html);
            $this->assertSame(1, substr_count($html, 'name="resource_ssh_memory_mb"'));
            $this->assertStringContainsString('x-model.number="plan.'.$environment.'.ssh.memory_mb"', $html);
            $this->assertSame($environment === 'development' ? 1 : 0, substr_count($html, 'name="resource_editor_memory_mb"'));
        }
        $html = view('aeris::environments.resource-fields', [
            'resourceDefaults' => ResourceAllocations::defaults('development'),
            'resourceProfileName' => 'development',
            'resourceCapacityEndpoint' => '/capacity',
            'resourceExisting' => false,
        ])->render();
        $this->assertStringNotContainsString('x-model.number="plan.development.ssh.memory_mb"', $html);
        $this->assertSame(1, substr_count($html, 'name="resource_ssh_memory_mb"'));
    }

    /**
     * Rejected resize submissions retain numeric model values for the next capacity check.
     *
     * @return void
     */
    public function test_resize_form_normalizes_old_numeric_input_without_replacing_invalid_values(): void
    {
        request()->setLaravelSession(session()->driver());
        session()->flashInput(['resource_ssh_memory_mb' => '1024', 'resource_disk_mb' => '0']);
        $html = view('aeris::environments.resource-fields', [
            'resourceDefaults' => ResourceAllocations::defaults('development'),
            'resourceProfileName' => 'development',
            'resourceCapacityEndpoint' => '/capacity',
        ])->render();
        $expected = ResourceAllocations::defaults('development');
        $expected['ssh']['memory_mb'] = 1024;
        $this->assertStringContainsString(Js::from($expected)->toHtml(), $html);
        session()->flashInput(['resource_ssh_memory_mb' => 'not-a-number', 'resource_disk_mb' => '0']);
        $html = view('aeris::environments.resource-fields', [
            'resourceDefaults' => ResourceAllocations::defaults('development'),
            'resourceProfileName' => 'development',
            'resourceCapacityEndpoint' => '/capacity',
        ])->render();
        $this->assertStringContainsString('not-a-number', $html);
    }
}
