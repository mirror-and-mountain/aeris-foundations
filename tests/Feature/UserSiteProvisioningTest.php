<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerSetup;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Jobs\ReplenishWorkerPool;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class UserSiteProvisioningTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeWorkerCapacity();
        $this->setUpPortalAuthentication();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'aeris.user_site_provisioning_enabled' => true,
        ]);
        $this->requireManagementMfa(false);
        Http::preventStrayRequests();
    }

    public function test_certificate_maintenance_does_not_reserve_or_dispatch_a_site(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $worker->forceFill(['pending_tls_renewal' => ['id' => 'renewal']])->saveOrFail();
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$org->id}/sites", $this->input())
            ->assertSessionHasErrors(['worker' => Copy::text('pages.workers.show.identity.paused')]);
        $this->assertDatabaseCount('sites', 0);
        $this->assertDatabaseCount('site_environments', 0);
        Http::assertNothingSent();
    }

    /**
     * Direct creation needs room for the worker's per-environment overhead.
     *
     * @return void
     */
    public function test_direct_site_creation_rejects_insufficient_worker_overhead(): void
    {
        [$user, $org] = $this->fixture();
        $total = ResourcePlans::total(['development' => ResourceAllocations::defaults('development')]);
        $status = $this->workerCapacity() + ['new_environment_overhead' => ['cpu_millis' => 100, 'memory_mb' => 64]];
        $status['remaining'] = ['cpu_millis' => $total['cpu_millis'] + 100, 'memory_mb' => $total['memory_mb'] + 63];
        Http::swap(new Factory);
        Http::fake(['worker.example/v1/worker' => Http::response([
            'service' => 'aeris-worker', 'api_version' => '1', 'resources' => $status,
        ])]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$org->id}/sites", $this->input())
            ->assertSessionHasErrors('resources');
        $this->assertDatabaseCount('sites', 0);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/sites'));
    }

    /**
     * Enforce organization scope and operator roles for destination changes.
     *
     * @return void
     */
    public function test_site_application_must_be_registered_sent_to_the_worker_and_immutable(): void
    {
        [$user, $org] = $this->fixture();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input() + ['application' => 'unknown'])->assertSessionHasErrors('application');
        Http::assertNothingSent();
        Http::fake(['worker.example/v1/sites' => Http::response($this->workerSite(), 202)]);
        $this->post("/organizations/{$org->id}/sites", $this->input())->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['application'] === 'meros');
        $site = $org->sites()->firstOrFail();
        $this->assertSame('meros', $site->application);
        $this->expectException(LogicException::class);
        $site->update(['application' => 'laravel']);
    }

    public function test_organization_backup_location_selection_and_authorization(): void
    {
        [$user, $org] = $this->fixture();
        $storage = Mockery::mock(CloudflareR2Storage::class)->makePartial();
        $storage->shouldReceive('owns')->andReturnUsing(fn (string $handle): bool => str_starts_with($handle, 'aeris-r2:'));
        $storage->shouldReceive('verifiedLocations')->andReturn(['aeris-r2:one' => 'Private bucket']);
        $this->app->instance(CloudflareR2Storage::class, $storage);
        Integration::where('provider', 'cloudflare')->firstOrFail()->update(['settings' => [
            'connected' => true, 'domains_enabled' => true, 'zone_name' => 'example.test', 'storage_enabled' => true,
        ]]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$org->id}/sites/create")->assertOk()->assertSee('Private bucket');
        $this->post("/organizations/{$org->id}/sites", $this->input() + ['backup_location' => 'aeris-r2:missing'])->assertSessionHasErrors('backup_location');
        Http::assertNothingSent();
        Http::fake(['worker.example/v1/sites' => Http::response($this->workerSite(), 202)]);
        $this->post("/organizations/{$org->id}/sites", $this->input() + ['backup_location' => 'aeris-r2:one'])->assertSessionHasNoErrors();
        $site = $org->sites()->firstOrFail();
        $this->assertSame('aeris-r2:one', $site->backup_location);
        $manager = User::factory()->create(['role' => PortalRole::OrganizationManager]);
        $this->actingAs($manager, 'web');
        $url = "/organizations/{$org->id}/sites/{$site->id}/backup-location";
        $this->put($url, ['backup_location' => 'aeris'])->assertNotFound();
        $manager->organizationAssignments()->create(['organization_id' => $org->id]);
        $this->put($url, ['backup_location' => 'aeris-r2:missing'])->assertSessionHasErrors('backup_location');
        $this->put($url, ['backup_location' => 'aeris'])->assertSessionHasNoErrors();
        $this->assertSame('aeris', $site->fresh()->backup_location);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $otherSite = $other->sites()->create(['application' => 'meros', 'slug' => 'other', 'title' => 'Other']);
        $this->put("/organizations/{$org->id}/sites/{$otherSite->id}/backup-location", ['backup_location' => 'aeris'])->assertNotFound();
        $manager->update(['role' => PortalRole::ViewOnly]);
        $this->get("/organizations/{$org->id}/sites/{$site->id}")->assertOk()->assertDontSee('name="backup_location"', false);
        $this->put($url, ['backup_location' => 'aeris-r2:one'])->assertForbidden();
        $this->assertSame('aeris', $site->fresh()->backup_location);
    }

    /**
     * Provision with the assigned worker, without using an existing domain.
     *
     * @return void
     */
    public function test_owner_provisions_with_an_assigned_worker_without_direct_domain_assignment(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $workerResult = $this->workerSite();
        Http::fake(function ($request) use (&$workerResult) {
            return Http::response($workerResult, $request->method() === 'POST' ? 202 : 200);
        });
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$org->id}/sites/create")
            ->assertOk()->assertDontSee(Copy::text('forms.sites.organization-creation.cloudflare-required'))
            ->assertDontSee('Your portal administrator provides the worker')
            ->assertSee('name="worker_connection_id"', false)->assertDontSee('name="domain_id"', false);
        $response = $this->post("/organizations/{$org->id}/sites", $this->input());
        $site = $org->sites()->firstOrFail();
        $response->assertRedirect("/organizations/{$org->id}/sites/{$site->id}")->assertSessionHas('status');
        $this->get("/organizations/{$org->id}/sites/{$site->id}")->assertOk()
            ->assertSee('status-provisioning')->assertSee('Site provisioning requested.');
        $this->assertNull($site->organization_domain_id);
        $this->assertTrue($site->developmentEnvironment->worker_claim_confirmed);
        $this->assertSame(45678, $site->developmentEnvironment->port);
        $this->assertStringNotContainsString('example-password', json_encode($site->load('environments')->toArray()));
        Http::assertSent(fn ($request) => $request->url() === 'https://worker.example/v1/sites'
            && $request['auto_port'] === true && $request['port'] === 0
            && $request['public_url'] === 'https://example-development.example.test' && $request['managed_ingress'] === true
            && $request['admin_password'] === 'example-password');
        $workerResult['status'] = 'ready';
        $this->post("/organizations/{$org->id}/sites/{$site->id}/refresh")
            ->assertRedirect()->assertSessionHas('status', 'Site Provisioned Successfully');
        $this->assertSame('ready', $site->developmentEnvironment->fresh()->status);
        $workerResult['url'] = 'https://other.example.test';
        $workerResult['status'] = 'stopped';
        $this->post("/organizations/{$org->id}/sites/{$site->id}/refresh")->assertSessionHasErrors('worker');
        $this->assertSame('ready', $site->developmentEnvironment->fresh()->status);
    }

    /**
     * Refuse site creation until Cloudflare is connected and the selected worker has a working tunnel.
     *
     * @return void
     */
    public function test_site_creation_requires_cloudflare_and_a_worker_tunnel(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->app->forgetInstance(CloudflareRouting::class);
        Integration::where('provider', 'cloudflare')->delete();
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$org->id}/sites";
        $this->get($path.'/create')->assertOk()->assertSee(Copy::text('forms.sites.organization-creation.cloudflare-required'))
            ->assertDontSee('name="admin_user"', false);
        $this->postJson($path, $this->input())->assertUnprocessable()
            ->assertJsonValidationErrors(['worker_connection_id' => Copy::text('messages.users.site-creation.cloudflare-required')]);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => [
            'connected' => true, 'domains_enabled' => true, 'zone_name' => 'example.test',
        ]]);
        Http::fake(['worker.example/v1/cloudflare/connector' => Http::response(['available' => false, 'running' => false])]);
        $this->postJson($path, $this->input())->assertUnprocessable()
            ->assertJsonValidationErrors('domain_id');
        $routing = $this->fakeCloudflareSiteRouting();
        $routing->shouldReceive('ensureWorkerTunnel')->once()->with($worker->id)
            ->andThrow(new CloudflareOperationException('The worker tunnel is not connected.'));
        $this->postJson($path, $this->input())->assertUnprocessable()
            ->assertJsonValidationErrors(['domain_id' => 'The worker tunnel is not connected.']);
        $this->assertDatabaseCount('sites', 0);
        $this->assertDatabaseCount('site_environments', 0);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/sites'));
    }

    /**
     * Prepare an unassigned worker tunnel when its first site is requested.
     *
     * @return void
     */
    public function test_first_site_prepares_worker_routing_before_reserving_site(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $routing = Mockery::mock(CloudflareRouting::class)->shouldIgnoreMissing();
        $routing->shouldReceive('siteUrl')->andReturnUsing(fn (): ?string => $worker->fresh()->cloudflare_enabled
            ? 'https://example-development.example.test' : null);
        $routing->shouldReceive('ensureWorkerTunnel')->once()->with($worker->id);
        $this->app->instance(CloudflareRouting::class, $routing);
        $setup = Mockery::mock(CloudflareWorkerSetup::class);
        $setup->shouldReceive('prepare')->once()->withArgs(function (WorkerConnection $connection) use ($worker): bool {
            $this->assertSame($worker->id, $connection->id);
            $this->assertDatabaseCount('sites', 0);
            $connection->forceFill(['cloudflare_enabled' => true])->saveOrFail();

            return true;
        });
        $this->app->instance(CloudflareWorkerSetup::class, $setup);
        Http::fake(['worker.example/v1/sites' => Http::response($this->workerSite(), 202)]);

        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$org->id}/sites", $this->input())->assertSessionHasNoErrors();
        $this->assertTrue($worker->fresh()->cloudflare_enabled);
        $this->assertDatabaseCount('sites', 1);
    }

    /**
     * Reject an invalid automatic hostname before creating any worker tunnel.
     *
     * @return void
     */
    public function test_first_site_validates_hostname_before_worker_setup(): void
    {
        [$user, $org] = $this->fixture();
        $this->app->forgetInstance(CloudflareRouting::class);
        $setup = Mockery::mock(CloudflareWorkerSetup::class);
        $setup->shouldNotReceive('prepare');
        $this->app->instance(CloudflareWorkerSetup::class, $setup);
        $input = $this->input();
        $input['slug'] = 'invalid_slug';

        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->postJson("/organizations/{$org->id}/sites", $input)->assertUnprocessable()
            ->assertJsonValidationErrors('domain_id');
        $this->assertDatabaseCount('sites', 0);
    }

    /**
     * Show site information and administrator fields only after capacity is confirmed.
     *
     * @return void
     */
    public function test_site_creation_form_groups_fields_in_order(): void
    {
        [$user, $org] = $this->fixture();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);

        $response = $this->get("/organizations/{$org->id}/sites/create")->assertOk()
            ->assertDontSee('<h2>Site provisioning', false)
            ->assertDontSee('Help with Site provisioning')
            ->assertSeeInOrder([
                'First environment', 'name="environment"', 'name="size"', 'name="worker_connection_id"',
                'Site information', 'name="title"', 'name="slug"',
                'WordPress administrator', 'name="admin_user"',
            ], false);
        $this->assertMatchesRegularExpression('/<div x-cloak x-show="ready">\\s*<section class="form-section">\\s*<h2>Site information.*?name="slug".*?<\\/section>\\s*<template x-if="administratorApplications.includes\\(application\\)">\\s*<section class="form-section">\\s*<h2>WordPress administrator.*?name="admin_user"/s', $response->getContent());
    }

    /**
     * Provision each non-development type without inventing a development record.
     *
     * @param  string  $name  Initial environment type.
     * @return void
     */
    #[DataProvider('initialEnvironmentTypes')]
    public function test_organization_can_start_with_any_environment_type(string $name): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $input = $this->input();
        $input['environment'] = $name;
        Http::fake(['worker.example/v1/sites' => Http::response(array_replace($this->workerSite(), [
            'url' => "https://example-{$name}.example.test", 'environment' => $name,
            'resources' => ResourceAllocations::defaults($name),
        ]), 202)]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$org->id}/sites/create")->assertOk()->assertSee('First environment')
            ->assertSee('value="production"', false)->assertSee('value="staging"', false);
        $this->post("/organizations/{$org->id}/sites", $input)->assertRedirect()->assertSessionHasNoErrors();
        $site = $org->sites()->with('rootEnvironment')->firstOrFail();
        $this->assertSame($name, $site->rootEnvironment->name);
        $this->assertNull($site->developmentEnvironment);
        $this->assertTrue($site->rootEnvironment->worker_claim_confirmed);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['environment'] === $name);
        $this->get("/organizations/{$org->id}/sites/{$site->id}")->assertOk()->assertSee(ucfirst($name));
    }

    /**
     * Provide every non-default initial environment type.
     *
     * @return array<string, array{string}> Supported initial types.
     */
    public static function initialEnvironmentTypes(): array
    {
        return ['staging' => ['staging'], 'production' => ['production']];
    }

    /**
     * Do not confirm a reservation if an older worker ignores its environment type.
     *
     * @return void
     */
    public function test_wrong_initial_environment_type_keeps_the_creation_reservation_unconfirmed(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $input = $this->input();
        $input['environment'] = 'production';
        Http::fake(['worker.example/v1/sites' => Http::response(array_replace($this->workerSite(), [
            'url' => 'http://localhost:45678', 'environment' => 'development',
        ]), 202)]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$org->id}/sites", $input)->assertSessionHasErrors('worker');
        $site = $org->sites()->firstOrFail();
        $this->assertSame('production', $site->rootEnvironment->name);
        $this->assertFalse($site->rootEnvironment->worker_claim_confirmed);
    }

    public function test_async_creation_returns_status_without_exposing_credentials(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$org->id}/sites";
        $this->postJson($path, array_replace($this->input(), ['slug' => 'INVALID']))
            ->assertUnprocessable()->assertJsonValidationErrors('slug')->assertDontSee('example-password');
        $response = $this->postJson($path, $this->input());
        $site = $org->sites()->firstOrFail();
        $response
            ->assertStatus(202)->assertJsonPath('message', Copy::text('messages.shared.runtime.site-provision-routed'))
            ->assertJsonPath('redirect_url', route('organizations.sites.show', [$org->id, $site->id]))
            ->assertSessionHas('status')
            ->assertDontSee('example-password');
        $this->assertTrue($site->developmentEnvironment->worker_claim_confirmed);
    }

    public function test_unassigned_organization_cannot_open_a_provisioning_form_or_create_a_site(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $org->workerAssignments()->delete();
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$org->id}/sites/create")->assertOk()
            ->assertSee('Assign a worker to this organization')->assertDontSee('>Create site</span>', false);
        $this->post("/organizations/{$org->id}/sites", $this->input())->assertNotFound();
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_assigned_portal_operator_can_choose_the_site_worker_and_create_on_behalf_of_the_organization(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $secondWorker = WorkerConnection::create(['name' => 'Second worker', 'url' => 'https://second-worker.example', 'token' => str_repeat('s', 32)]);
        $org->workerAssignments()->create(['worker_connection_id' => $secondWorker->id]);
        $manager = $this->signInManager();
        $manager->update(['role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $org->id]);
        $this->actingAs($manager, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        Http::fake(['second-worker.example/v1/sites' => Http::response($this->workerSite(), 202)]);

        $this->get("/organizations/{$org->id}/sites/create")->assertOk()
            ->assertSee('Assigned worker')->assertSee('Second worker')
            ->assertSee('window.location.assign(body.redirect_url)', false)
            ->assertSee('window.aerisNotify', false)->assertSee('busy || uncertain', false);
        $response = $this->post("/organizations/{$org->id}/sites", array_replace($this->input(), ['worker_connection_id' => $secondWorker->id]));
        $site = $org->sites()->firstOrFail();
        $response->assertRedirect("/organizations/{$org->id}/sites/{$site->id}")->assertSessionHasNoErrors();
        $this->get("/organizations/{$org->id}/sites/{$site->id}")->assertOk()->assertSee('status-provisioning');
        $this->assertSame($secondWorker->id, $site->developmentEnvironment->worker_connection_id);
        Http::assertSent(fn ($request) => $request->url() === 'https://second-worker.example/v1/sites');
        Http::assertSentCount(2);
    }

    public function test_async_portal_site_creation_returns_management_site_url(): void
    {
        [, $org, $domain, $worker] = $this->fixture();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);

        $response = $this->postJson("/organizations/{$org->id}/sites",
            $this->input() + ['worker_connection_id' => $worker->id]);
        $site = $org->sites()->firstOrFail();
        $response->assertStatus(202)
            ->assertJsonPath('redirect_url', route('organizations.sites.show', [$org->id, $site->id]))
            ->assertSessionHas('status')->assertDontSee('example-password');
        $this->get("/organizations/{$org->id}/sites/{$site->id}")->assertOk()
            ->assertSee('status-provisioning')->assertSee('Site provisioning requested.');
    }

    public function test_async_creation_reports_uncertain_worker_outcome_and_retains_reservation(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(fn ($request) => str_ends_with($request->url(), '/v1/worker') ? null : throw new ConnectionException('timeout'));
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->postJson("/organizations/{$org->id}/sites", $this->input())
            ->assertStatus(409)->assertJsonPath('message', 'Aeris could not confirm whether the request succeeded. The reservation is still in place. Check the operation status; do not retry until the outcome is confirmed.')
            ->assertDontSee('example-password');
        $this->assertFalse($org->sites()->firstOrFail()->developmentEnvironment->worker_claim_confirmed);
    }

    public function test_site_record_displays_wordpress_refresh_failure(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Original', 'slug' => 'example']);
        $site->forceFill(['organization_domain_id' => $domain->id])->save();
        $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'url' => 'https://example.test', 'port' => 45678,
        ]);
        Http::fake(['worker.example/v1/sites/example/refresh-wordpress' => Http::response([], 500)]);
        $record = "/organizations/{$org->id}/sites/{$site->id}";
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->from($record)->followingRedirects()->post("$record/refresh", ['source' => 'wordpress'])
            ->assertOk()->assertSee('Aeris could not refresh the site from the worker. Check the worker connection and try again.');
        $this->assertSame('Original', $site->fresh()->title);
    }

    public function test_unassigned_worker_is_rejected_before_worker_requests(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$org->id}/sites";
        $org->workerAssignments()->delete();
        $this->post($path, $this->input())->assertNotFound();
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_uncertain_worker_result_reserves_domain_until_management_review(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(fn ($request) => str_ends_with($request->url(), '/v1/worker') ? null : throw new ConnectionException('timeout'));
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input())
            ->assertRedirect()->assertSessionHasErrors('worker');
        $site = $org->sites()->firstOrFail();
        $site->forceFill(['organization_domain_id' => $domain->id])->saveOrFail();
        $this->assertFalse($site->developmentEnvironment->worker_claim_confirmed);
        $this->assertSame('failed', $site->developmentEnvironment->status);
        $this->delete("/organizations/{$org->id}/domains/{$domain->id}", ['confirmation' => $domain->hostname])->assertSessionHasErrors('domain');
        $this->signInManager();
        session()->forget('auth.password_confirmed_at');
        $path = "/organizations/{$org->id}/sites/{$site->id}/release-reservation";
        $this->post($path, ['confirmation' => 'example', 'inspected' => 1])->assertRedirect('/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$org->id}/sites/{$site->id}")
            ->assertOk()->assertSee('Development was not confirmed on its worker')
            ->assertSee('aria-label="Release reservation"', false)->assertSee('Release reservation only');
        $this->post($path, ['confirmation' => 'example'])->assertSessionHasErrors('inspected');
        $this->post($path, ['confirmation' => 'wrong', 'inspected' => 1])->assertSessionHasErrors('confirmation');
        $this->from("/organizations/{$org->id}/sites/{$site->id}")
            ->post($path, ['confirmation' => 'example', 'inspected' => 1])
            ->assertRedirect("/organizations/{$org->id}")->assertSessionHas('status');
        $this->assertDatabaseCount('sites', 0);
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
    }

    public function test_operator_can_create_organization_sites(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $default = str_repeat('b', 32);
        $chosen = str_repeat('c', 32);
        $integration = Integration::where('provider', 'cloudflare')->firstOrFail();
        $integration->update(['settings' => $integration->settings + [
            'default_hosting_zone_id' => $default,
            'hosting_zones' => [
                $default => ['name' => 'default.test', 'active' => true, 'verified' => true],
                $chosen => ['name' => 'example.test', 'active' => true, 'verified' => true],
            ],
        ]]);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$org->id}")->assertOk()->assertSee('Create a site');
        $this->get("/organizations/{$org->id}/sites/create")->assertOk()
            ->assertSee('value="'.$default.'" selected', false)->assertSee('example.test');
        $this->post("/organizations/{$org->id}/sites",
            $this->input() + ['worker_connection_id' => $worker->id, 'cloudflare_zone_id' => $chosen])->assertRedirect()->assertSessionHasNoErrors();
        $site = $org->sites()->firstOrFail();
        $this->assertSame($worker->id, $site->developmentEnvironment->worker_connection_id);
        $this->assertSame($chosen, $site->cloudflare_zone_id);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->get("/organizations/{$org->id}/sites/create")->assertOk();
    }

    /**
     * A direct site reservation queues replenishment before the worker's installation result.
     *
     * @return void
     */
    public function test_direct_site_reservation_triggers_replenishment_even_if_worker_creation_fails(): void
    {
        [, $org, , $worker] = $this->fixture();
        $settings = PortalSetting::current();
        $settings->forceFill(['id' => 1, 'customer_portals_enabled' => true])->saveOrFail();
        $pool = $this->placementPool();
        $size = $pool->provider_size_id;
        $profile = DB::table('provisioning_profiles')->insertGetId(['name' => 'Automatic', 'provider_size_id' => $size,
            'api_port' => 8443, 'system_disk_gb' => 40, 'site_cpu_millis' => 3600, 'site_memory_mb' => 7000,
            'site_disk_mb' => 20000, 'worker_version' => 'v1.0.0', 'runtime_version' => 'v1.0.0',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64)]);
        $pool->update(['automatic_profile_id' => $profile, 'automatic_addresses' => ['10.0.0.10/24']]);
        $status = $this->poolWorkerCapacity();
        $worker->forceFill(['worker_pool_id' => $pool->id, 'resource_status' => $status,
            'connection_status' => 'online', 'checked_at' => now()])->saveOrFail();
        config(['aeris.worker_bundle_queue_connection' => 'database', 'queue.connections.database.driver' => 'database']);
        Bus::fake([ReplenishWorkerPool::class]);
        Http::fake(['worker.example/v1/sites' => function () use ($pool) {
            Bus::assertDispatched(ReplenishWorkerPool::class, fn (ReplenishWorkerPool $job): bool => $job->poolId === $pool->id);

            return Http::response([], 500);
        }]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input() + ['worker_connection_id' => $worker->id])
            ->assertSessionHasErrors('worker');
        $this->assertSame('failed', $org->sites()->firstOrFail()->developmentEnvironment->status);
        Bus::assertDispatchedTimes(ReplenishWorkerPool::class, 1);
    }

    /**
     * Keep domain assignment out of creation for both actors and all service states.
     *
     * @return void
     */
    public function test_site_creation_cannot_bypass_custom_domain_service_setup(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->signInManager();
        $this->actingAs($user, 'web')->withSession([
            'auth.password_confirmed_at' => time(), 'auth.password_confirmed_at' => time(),
        ]);
        Http::fake();
        foreach ([null, ['connected' => false], ['connected' => true, 'domains_enabled' => false],
            ['connected' => true, 'domains_enabled' => true]] as $settings) {
            Integration::where('provider', 'cloudflare')->delete();
            if ($settings !== null) {
                Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => $settings]);
            }
            $path = "/organizations/{$org->id}/sites";
            $this->get($path.'/create')->assertOk()->assertDontSee('name="domain_id"', false);
            $input = $this->input() + ['domain_id' => $domain->id, 'worker_connection_id' => $worker->id];
            $this->postJson($path, $input)->assertUnprocessable()->assertJsonValidationErrors('domain_id');
        }
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    /**
     * Ignore stored limits while preserving global slug reservations.
     *
     * @return void
     */
    public function test_stored_site_limit_does_not_block_creation_or_allow_slug_reuse(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $org->update(['site_limit' => 0]);
        $org->sites()->create(['application' => 'meros', 'title' => 'Existing', 'slug' => 'existing']);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$org->id}/sites";
        $this->post($path, $this->input())->assertRedirect()->assertSessionHas('status');
        $this->post($path, $this->input())->assertSessionHasErrors('site');
        $this->assertSame(2, $org->sites()->count());
        $this->assertSame(0, $org->fresh()->site_limit);
        Http::assertSentCount(2);
    }

    public function test_stale_refresh_cannot_overwrite_a_newer_result(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(function ($request) use (&$site) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return null;
            }
            if ($request->method() === 'POST') {
                return Http::response($this->workerSite(), 202);
            }
            $site->developmentEnvironment()->update(['status' => 'stopped', 'status_revision' => 1]);

            return Http::response(array_replace($this->workerSite(), ['status' => 'ready']));
        });
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input())->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $this->post("/organizations/{$org->id}/sites/{$site->id}/refresh")->assertStatus(409);
        $this->assertSame('stopped', $site->developmentEnvironment->status);
    }

    public function test_stale_creation_response_cannot_confirm_a_replacement_reservation(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(function ($request) use ($org, $domain, $worker) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return null;
            }
            $original = $org->sites()->firstOrFail();
            $original->developmentEnvironment()->delete();
            $original->deleteOrFail();
            $replacement = $org->sites()->make(['application' => 'meros', 'slug' => 'example', 'title' => 'Replacement']);
            $replacement->organization_domain_id = $domain->id;
            $replacement->saveOrFail();
            $replacement->environments()->create([
                'name' => 'development', 'worker_site_slug' => 'example',
                'worker_connection_id' => $worker->id, 'status' => 'provisioning', 'worker_claim_confirmed' => false,
            ]);

            return Http::response($this->workerSite(), 202);
        });
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$org->id}/sites", $this->input())->assertNotFound();
        $replacement = $org->sites()->firstOrFail();
        $this->assertSame('Replacement', $replacement->title);
        $this->assertFalse($replacement->developmentEnvironment->worker_claim_confirmed);
    }

    public function test_confirmed_user_site_can_be_deleted_without_removing_domain(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(fn ($request) => $request->method() === 'POST'
            ? Http::response($this->workerSite(), 202) : Http::response(['status' => 'deleted']));
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input())->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $path = "/organizations/{$org->id}/sites/{$site->id}";
        $this->delete($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->delete($path, ['confirmation' => 'example'])->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseCount('sites', 0);
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'https://worker.example/v1/sites/example' && $request['confirmation'] === 'example');
    }

    public function test_uncertain_deletion_blocks_retry_and_requires_management_inspection(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $deletionCalls = 0;
        Http::fake(function ($request) use (&$deletionCalls) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return null;
            }
            if ($request->method() === 'POST') {
                return Http::response($this->workerSite(), 202);
            }
            $deletionCalls++;
            throw new ConnectionException('timeout');
        });
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input())->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $path = "/organizations/{$org->id}/sites/{$site->id}";
        $site->forceFill(['organization_domain_id' => $domain->id])->saveOrFail();
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertTrue($site->developmentEnvironment->fresh()->worker_deletion_pending);
        $this->delete($path, ['confirmation' => 'example'])->assertStatus(409);
        $this->post("$path/refresh")->assertNotFound();
        $this->delete("/organizations/{$org->id}/domains/{$domain->id}", ['confirmation' => $domain->hostname])->assertSessionHasErrors('domain');
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$org->id}/sites/{$site->id}/release-reservation", ['confirmation' => 'example', 'inspected' => 1])
            ->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseCount('sites', 0);
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        $this->assertSame(1, $deletionCalls);
    }

    /**
     * Keep an independently managed organization hostname when its site is deleted.
     *
     * @return void
     */
    public function test_unrelated_domain_hostname_reservation_survives_site_deletion(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(fn ($request) => $request->method() === 'POST'
            ? Http::response($this->workerSite(), 202) : Http::response(['status' => 'deleted']));
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input())->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $site->forceFill(['organization_domain_id' => $domain->id])->saveOrFail();
        $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'creating',
        ]);
        $this->delete("/organizations/{$org->id}/sites/{$site->id}", ['confirmation' => 'example'])->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        $this->assertDatabaseHas('cloudflare_hostnames', ['organization_domain_id' => $domain->id, 'state' => 'creating']);
    }

    public function test_user_can_stop_remove_and_start_confirmed_site_containers(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(function ($request) {
            $status = match (basename($request->url())) {
                'stop' => 'stopped',
                'remove' => 'removed',
                'start' => 'ready',
                default => 'provisioning',
            };

            return Http::response(array_replace($this->workerSite(), ['status' => $status]), $status === 'provisioning' ? 202 : 200);
        });
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input())->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $site->developmentEnvironment()->update(['status' => 'ready']);
        $path = "/organizations/{$org->id}/sites/{$site->id}/lifecycle";
        foreach (['stop' => 'stopped', 'remove' => 'removed', 'start' => 'ready'] as $action => $status) {
            $this->post($path, ['action' => $action])->assertRedirect()->assertSessionHas('status', match ($action) {
                'stop' => 'Environment Stopped Successfully',
                'remove' => 'Environment containers removed.',
                'start' => 'Environment Started Successfully',
            });
            $environment = $site->developmentEnvironment->fresh();
            $this->assertSame($status, $environment->status);
            $this->assertNull($environment->worker_action_pending);
        }
        Http::assertSentCount(5);
    }

    public function test_uncertain_user_action_requires_management_review_and_refresh(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/stop')) {
                throw new ConnectionException('timeout');
            }

            return Http::response($this->workerSite(), $request->method() === 'POST' ? 202 : 200);
        });
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input())->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $site->developmentEnvironment()->update(['status' => 'ready']);
        $base = "/organizations/{$org->id}/sites/{$site->id}";
        $this->post("$base/lifecycle", ['action' => 'stop'])->assertSessionHasErrors('worker');
        $this->assertSame('stop', $site->developmentEnvironment->fresh()->worker_action_pending);
        $this->post("$base/lifecycle", ['action' => 'stop'])->assertStatus(409);
        $this->post("$base/refresh")->assertNotFound();
        $this->delete($base, ['confirmation' => 'example'])->assertStatus(409);
        $this->signInManager();
        session()->forget('auth.password_confirmed_at');
        $release = "/organizations/{$org->id}/sites/{$site->id}/release-action";
        $this->post($release, ['confirmation' => 'example', 'inspected' => 1])->assertRedirect('/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post($release, ['confirmation' => 'example'])->assertSessionHasErrors('inspected');
        $this->post($release, ['confirmation' => 'wrong', 'inspected' => 1])->assertSessionHasErrors('confirmation');
        $this->post($release, ['confirmation' => 'example', 'inspected' => 1])->assertSessionHas('status');
        $this->assertSame('unknown', $site->developmentEnvironment->fresh()->status);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("$base/lifecycle", ['action' => 'stop'])->assertStatus(409);
        $this->delete($base, ['confirmation' => 'example'])->assertStatus(409);
        $this->post("$base/refresh")->assertSessionHas('status');
        $this->assertSame('provisioning', $site->developmentEnvironment->fresh()->status);
    }

    public function test_old_user_action_response_cannot_confirm_a_replacement_action(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake(function ($request) use (&$site) {
            if (str_ends_with($request->url(), '/stop')) {
                $environment = $site->developmentEnvironment->fresh();
                $environment->update([
                    'worker_action_pending' => 'stop',
                    'status_revision' => $environment->status_revision + 2,
                ]);

                return Http::response(array_replace($this->workerSite(), ['status' => 'stopped']));
            }

            return Http::response($this->workerSite(), 202);
        });
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$org->id}/sites", $this->input())->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $site->developmentEnvironment()->update(['status' => 'ready']);
        $this->post("/organizations/{$org->id}/sites/{$site->id}/lifecycle", ['action' => 'stop'])->assertStatus(409);
        $this->assertSame('stop', $site->developmentEnvironment->fresh()->worker_action_pending);
        $this->assertSame('ready', $site->developmentEnvironment->fresh()->status);
    }

    private function fixture(): array
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        $org = Organization::create(['name' => 'Example', 'slug' => 'example-org']);
        $domain = $org->domains()->create(['hostname' => 'example.test', 'verification_token' => str_repeat('a', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => 'example.test'])->saveOrFail();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->fakeCloudflareSiteRouting();

        return [$user, $org, $domain, $worker];
    }

    /**
     * Build a creation request without assigning a custom domain.
     *
     * @return array<string, string> Site creation input.
     */
    private function input(): array
    {
        return [
            'slug' => 'example', 'title' => 'Example',
            'worker_connection_id' => WorkerConnection::where('name', 'Worker')->value('id'),
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0,
        ];
    }

    /**
     * Return the worker's local-only provisioning response.
     *
     * @return array<string, string|int> Worker site response.
     */
    private function workerSite(): array
    {
        return ['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'https://example-development.example.test', 'status' => 'provisioning',
            'resources' => ResourceAllocations::defaults('development'),
            'reserve_all_environments' => false,
            'resource_plan' => ResourcePlans::fromAllocation(ResourceAllocations::defaults('development'), 'development')];
    }
}
