<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\DomainDns;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class UserSiteProvisioningTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'aeris.organizations_enabled' => true,
            'aeris.users_enabled' => true,
            'aeris.user_site_provisioning_enabled' => true,
        ]);
        Http::preventStrayRequests();
    }

    public function test_owner_provisions_with_a_verified_domain_and_assigned_worker(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        $workerResult = $this->workerSite();
        Http::fake(function ($request) use (&$workerResult) {
            return Http::response($workerResult, $request->method() === 'POST' ? 202 : 200);
        });
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$org->id}/sites/create")
            ->assertOk()->assertSee('example.test')->assertSee('Your portal administrator provides the worker')
            ->assertDontSee('name="worker_connection_id"', false);
        $response = $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker));
        $site = $org->sites()->firstOrFail();
        $response->assertRedirect("/user/organizations/{$org->id}/sites/{$site->id}")->assertSessionHas('status');
        $this->get("/user/organizations/{$org->id}/sites/{$site->id}")->assertOk()
            ->assertSee('status-provisioning')->assertSee('Site provisioning requested.');
        $this->assertSame($domain->id, $site->organization_domain_id);
        $this->assertTrue($site->developmentEnvironment->worker_claim_confirmed);
        $this->assertSame(45678, $site->developmentEnvironment->port);
        $this->assertStringNotContainsString('example-password', json_encode($site->load('environments')->toArray()));
        Http::assertSent(fn ($request) => $request->url() === 'https://worker.example/v1/sites'
            && $request['auto_port'] === true && $request['port'] === 0
            && $request['public_url'] === 'https://example.test'
            && $request['admin_password'] === 'example-password');
        $workerResult['status'] = 'ready';
        $this->post("/user/organizations/{$org->id}/sites/{$site->id}/refresh")
            ->assertRedirect()->assertSessionHas('status');
        $this->assertSame('ready', $site->developmentEnvironment->fresh()->status);
        $workerResult['url'] = 'https://other.example.test';
        $workerResult['status'] = 'stopped';
        $this->post("/user/organizations/{$org->id}/sites/{$site->id}/refresh")->assertSessionHasErrors('worker');
        $this->assertSame('ready', $site->developmentEnvironment->fresh()->status);
        $this->delete("/user/organizations/{$org->id}/domains/{$domain->id}")->assertSessionHasErrors('domain');
    }

    public function test_organization_can_provision_a_localhost_site_without_cloudflare_or_a_domain(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $input = $this->input($domain, $worker);
        unset($input['domain_id']);
        Http::fake(['worker.example/v1/sites' => Http::response(array_replace($this->workerSite(), ['url' => 'http://localhost:45678']), 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$org->id}/sites/create")->assertOk()->assertSee('Use a worker-local address');
        $this->post("/user/organizations/{$org->id}/sites", $input)->assertRedirect()->assertSessionHasNoErrors();
        $site = $org->sites()->firstOrFail();
        $this->assertNull($site->organization_domain_id);
        $this->assertSame('http://localhost:45678', $site->developmentEnvironment->url);
        $this->assertDatabaseCount('site_address_claims', 0);
        Http::assertSent(fn ($request) => ! isset($request['public_url']) && ! isset($request['managed_ingress']));
    }

    public function test_async_creation_returns_status_without_exposing_credentials(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$org->id}/sites";
        $this->postJson($path, array_replace($this->input($domain, $worker), ['slug' => 'INVALID']))
            ->assertUnprocessable()->assertJsonValidationErrors('slug')->assertDontSee('example-password');
        $response = $this->postJson($path, $this->input($domain, $worker));
        $site = $org->sites()->firstOrFail();
        $response
            ->assertStatus(202)->assertJsonPath('message', 'Site provisioning requested. DNS, TLS and external routing are not configured or verified.')
            ->assertJsonPath('redirect_url', route('user.organizations.sites.show', [$org->id, $site->id]))
            ->assertSessionHas('status')
            ->assertDontSee('example-password');
        $this->assertTrue($site->developmentEnvironment->worker_claim_confirmed);
    }

    public function test_user_cannot_choose_a_worker_even_if_it_is_assigned(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->postJson("/user/organizations/{$org->id}/sites", $this->input($domain, $worker) + ['worker_connection_id' => $worker->id])
            ->assertUnprocessable()->assertJsonValidationErrors('worker_connection_id');
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_unassigned_organization_cannot_open_a_provisioning_form_or_create_a_site(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $org->workerAssignments()->delete();
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$org->id}/sites/create")->assertOk()
            ->assertSee('A worker must be assigned')->assertDontSee('>Create site</span>', false);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertNotFound();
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
        $this->actingAs(User::factory()->create(), 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->dns($domain);
        Http::fake(['second-worker.example/v1/sites' => Http::response($this->workerSite(), 202)]);

        $this->get("/management/organizations/{$org->id}/sites/create")->assertOk()
            ->assertSee('Assigned worker')->assertSee('Second worker')
            ->assertSee('window.location.assign(body.redirect_url)', false)
            ->assertSee('x-show="uncertain" href=', false);
        $response = $this->post("/management/organizations/{$org->id}/sites", $this->input($domain, $worker) + ['worker_connection_id' => $secondWorker->id]);
        $site = $org->sites()->firstOrFail();
        $response->assertRedirect("/management/organizations/{$org->id}/sites/{$site->id}")->assertSessionHasNoErrors();
        $this->get("/management/organizations/{$org->id}/sites/{$site->id}")->assertOk()->assertSee('status-provisioning');
        $this->assertSame($secondWorker->id, $site->developmentEnvironment->worker_connection_id);
        Http::assertSent(fn ($request) => $request->url() === 'https://second-worker.example/v1/sites');
        Http::assertSentCount(1);
    }

    public function test_async_portal_site_creation_returns_management_site_url(): void
    {
        [, $org, $domain, $worker] = $this->fixture();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->dns($domain);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);

        $response = $this->postJson("/management/organizations/{$org->id}/sites",
            $this->input($domain, $worker) + ['worker_connection_id' => $worker->id]);
        $site = $org->sites()->firstOrFail();
        $response->assertStatus(202)
            ->assertJsonPath('redirect_url', route('organizations.sites.show', [$org->id, $site->id]))
            ->assertSessionHas('status')->assertDontSee('example-password');
        $this->get("/management/organizations/{$org->id}/sites/{$site->id}")->assertOk()
            ->assertSee('status-provisioning')->assertSee('Site provisioning requested.');
    }

    public function test_async_creation_reports_uncertain_worker_outcome_and_retains_reservation(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->postJson("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))
            ->assertStatus(409)->assertJsonPath('message', 'The worker request failed or its outcome is unknown. The reservation was retained; ask management to inspect it.')
            ->assertDontSee('example-password');
        $this->assertFalse($org->sites()->firstOrFail()->developmentEnvironment->worker_claim_confirmed);
    }

    public function test_organization_site_table_preserves_role_and_pending_action_controls(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $environment = $org->sites()->firstOrFail()->developmentEnvironment;
        $environment->update(['status' => 'ready']);
        $site = $environment->site;
        $record = "/user/organizations/{$org->id}/sites/{$site->id}";
        $this->get($record)->assertOk()->assertSee('Refresh environment status')->assertSee('Stop containers')
            ->assertSee('Permanently delete site')->assertSee('name="confirmation"', false);
        $response = $this->get("/user/organizations/{$org->id}");
        $response
            ->assertOk()->assertSee('<table class="site-table">', false)->assertSee('Search sites')
            ->assertSee($record)->assertDontSee('name="action"', false)
            ->assertDontSee('name="confirmation"', false)->assertDontSee('<details class="site-action-dropdown"', false);

        $environment->update(['worker_action_pending' => 'stop']);
        $this->get($record)->assertSee('operation is unconfirmed or in progress')->assertDontSee('Stop containers')
            ->assertDontSee('Permanently delete site');
        $this->get("/user/organizations/{$org->id}")
            ->assertSee('operation or reservation needs review')->assertDontSee('Stop containers')
            ->assertDontSee('Permanently delete site');

        $environment->update(['worker_action_pending' => null]);
        $viewer = User::factory()->create();
        $org->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer, 'web')->get("/user/organizations/{$org->id}")
            ->assertOk()->assertSee('Example')->assertDontSee('Stop containers')
            ->assertDontSee('Permanently delete site');
        $this->get($record)->assertOk()->assertDontSee('Stop containers')->assertDontSee('Permanently delete site');
        $this->actingAs($user, 'web');
        config(['aeris.user_site_provisioning_enabled' => false]);
        $this->get($record)->assertOk()->assertDontSee('Refresh environment status')->assertDontSee('Permanently delete site');
    }

    public function test_feature_role_password_and_organization_boundaries_are_enforced(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        Http::fake();
        $path = "/user/organizations/{$org->id}/sites";
        $this->actingAs($user, 'web')->get("$path/create")->assertRedirect('/user/confirm-password');
        $this->assertSame("$path/create", session('user.password_intended'));
        $this->withSession(['user.password_confirmed_at' => time()]);
        config(['aeris.user_site_provisioning_enabled' => false]);
        $this->post($path, $this->input($domain, $worker))->assertNotFound();
        config(['aeris.user_site_provisioning_enabled' => true]);
        $viewer = User::factory()->create();
        $org->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer, 'web')->post($path, $this->input($domain, $worker))->assertForbidden();
        $outsider = User::factory()->create();
        $this->actingAs($outsider, 'web')->post($path, $this->input($domain, $worker))->assertNotFound();
        $org->update(['require_mfa' => true]);
        $this->actingAs($user, 'web')->post($path, $this->input($domain, $worker))->assertForbidden();
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_site_information_refresh_is_scoped_and_preserves_site_and_domain_identifiers(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $site = $org->sites()->create(['title' => 'Original', 'slug' => 'example']);
        $site->forceFill(['organization_domain_id' => $domain->id])->save();
        $environment = $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'url' => 'https://example.test', 'port' => 45678,
        ]);
        $path = "/user/organizations/{$org->id}/sites/{$site->id}/refresh";
        $updated = array_replace($this->workerSite(), ['status' => 'ready', 'title' => 'WordPress title', 'url' => 'https://public.example.test']);
        Http::fake(function () use (&$updated) {
            return Http::response($updated);
        });
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$org->id}/sites/{$site->id}")->assertSee('Update site information');
        $this->post($path, ['source' => 'wordpress'])->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseHas('sites', ['id' => $site->id, 'slug' => 'example', 'title' => 'WordPress title', 'organization_domain_id' => $domain->id]);
        $this->assertDatabaseHas('site_environments', ['id' => $environment->id, 'worker_site_slug' => 'example', 'url' => 'https://public.example.test']);
        $this->get("/user/organizations/{$org->id}/sites/{$site->id}")->assertSee('href="https://public.example.test"', false)
            ->assertSee('href="https://public.example.test/wp-admin/"', false)->assertSee('>running</span>', false);
        $this->get("/user/organizations/{$org->id}")->assertOk()->assertDontSee('href="https://public.example.test/wp-admin/"', false);
        $updated = array_replace($updated, ['title' => 'Wrong site', 'url' => 'https://other.example.test']);
        $this->post($path)->assertSessionHasErrors('worker');
        $updated['port'] = 12345;
        $this->post($path, ['source' => 'wordpress'])->assertSessionHasErrors('worker');
        $this->assertSame('WordPress title', $site->fresh()->title);
        $this->assertSame('https://public.example.test', $environment->fresh()->url);
        $viewer = User::factory()->create();
        $org->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer, 'web')->post($path, ['source' => 'wordpress'])->assertForbidden();
        $this->get("/user/organizations/{$org->id}/sites/{$site->id}")->assertOk()
            ->assertSee('href="https://public.example.test/wp-admin/"', false)
            ->assertDontSee('Update site information')->assertDontSee('Stop containers');
        $this->get("/user/organizations/{$org->id}")->assertOk()
            ->assertDontSee('href="https://public.example.test/wp-admin/"', false)
            ->assertDontSee('Update site information')->assertDontSee('Permanently delete site');
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get("/management/organizations/{$org->id}/sites/{$site->id}")->assertOk()
            ->assertSee('href="https://public.example.test/wp-admin/"', false)->assertSee('Stop containers');
        $this->actingAs($user, 'web');
        $environment->update(['status' => 'stopped']);
        Http::fake();
        $this->post($path, ['source' => 'wordpress'])->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_site_record_displays_wordpress_refresh_failure(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $site = $org->sites()->create(['title' => 'Original', 'slug' => 'example']);
        $site->forceFill(['organization_domain_id' => $domain->id])->save();
        $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'url' => 'https://example.test', 'port' => 45678,
        ]);
        Http::fake(['worker.example/v1/sites/example/refresh-wordpress' => Http::response([], 500)]);
        $record = "/user/organizations/{$org->id}/sites/{$site->id}";
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->from($record)->followingRedirects()->post("$record/refresh", ['source' => 'wordpress'])
            ->assertOk()->assertSee('Could not refresh the worker site.');
        $this->assertSame('Original', $site->fresh()->title);
    }

    public function test_quota_and_unassigned_worker_are_enforced_before_worker_requests(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $org->update(['site_limit' => 0]);
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$org->id}/sites";
        $this->post($path, $this->input($domain, $worker))->assertSessionHasErrors('site');
        $org->update(['site_limit' => 1]);
        $org->workerAssignments()->delete();
        $this->post($path, $this->input($domain, $worker))->assertNotFound();
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_uncertain_worker_result_reserves_domain_until_management_review(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))
            ->assertRedirect()->assertSessionHasErrors('worker');
        $site = $org->sites()->firstOrFail();
        $this->assertFalse($site->developmentEnvironment->worker_claim_confirmed);
        $this->assertSame('failed', $site->developmentEnvironment->status);
        $this->delete("/user/organizations/{$org->id}/domains/{$domain->id}")->assertSessionHasErrors('domain');
        $this->signInManager();
        $path = "/management/organizations/{$org->id}/sites/{$site->id}/release-reservation";
        $this->post($path, ['confirmation' => 'example', 'inspected' => 1])->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/management/organizations/{$org->id}/sites/{$site->id}")
            ->assertOk()->assertSee('Unconfirmed reservation')->assertSee('Release reservation only');
        $this->post($path, ['confirmation' => 'example'])->assertSessionHasErrors('inspected');
        $this->post($path, ['confirmation' => 'wrong', 'inspected' => 1])->assertSessionHasErrors('confirmation');
        $this->from("/management/organizations/{$org->id}/sites/{$site->id}")
            ->post($path, ['confirmation' => 'example', 'inspected' => 1])
            ->assertRedirect("/management/organizations/{$org->id}")->assertSessionHas('status');
        $this->assertDatabaseCount('sites', 0);
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
    }

    public function test_portal_operator_can_create_organization_sites_when_user_provisioning_is_disabled(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        config(['aeris.user_site_provisioning_enabled' => false]);
        $this->dns($domain);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/management/organizations/{$org->id}")->assertOk()->assertSee('Create a site');
        $this->get("/management/organizations/{$org->id}/sites/create")->assertOk();
        $this->post("/management/organizations/{$org->id}/sites",
            $this->input($domain, $worker) + ['worker_connection_id' => $worker->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($worker->id, $org->sites()->firstOrFail()->developmentEnvironment->worker_connection_id);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->get("/user/organizations/{$org->id}/sites/create")->assertNotFound();
    }

    public function test_dns_ownership_is_rechecked_before_reservation(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->andReturn([]);
        $this->app->instance(DomainDns::class, $dns);
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertSessionHasErrors('domain_id');
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_site_creation_rejects_unverified_and_other_organizations_domains(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $foreign = $other->domains()->create(['hostname' => 'other.test', 'verification_token' => str_repeat('b', 64)]);
        $foreign->forceFill(['verified_at' => now(), 'verified_hostname' => 'other.test'])->saveOrFail();
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$org->id}/sites";
        $this->post($path, $this->input($foreign, $worker))->assertNotFound();
        $domain->forceFill(['verified_at' => null, 'verified_hostname' => null])->saveOrFail();
        $this->post($path, $this->input($domain, $worker))->assertNotFound();
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_site_creation_rechecks_membership_after_dns_lookup(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->andReturnUsing(function () use ($org, $user, $domain) {
            $org->users()->detach($user);

            return ['aeris-domain-verification='.$domain->verification_token];
        });
        $this->app->instance(DomainDns::class, $dns);
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertNotFound();
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_existing_site_counts_against_limit_and_domain_cannot_be_reused(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $org->update(['site_limit' => 1]);
        $this->dns($domain, 2);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$org->id}/sites";
        $this->post($path, $this->input($domain, $worker))->assertRedirect()->assertSessionHas('status');
        $this->post($path, array_replace($this->input($domain, $worker), ['slug' => 'second']))->assertSessionHasErrors('site');
        $org->update(['site_limit' => null]);
        $this->post($path, array_replace($this->input($domain, $worker), ['slug' => 'second']))->assertSessionHasErrors('site');
        $this->assertSame(1, $org->sites()->count());
        Http::assertSentCount(1);
    }

    public function test_refresh_rechecks_membership_after_the_worker_response(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(function ($request) use ($org, $user) {
            if ($request->method() === 'POST') {
                return Http::response($this->workerSite(), 202);
            }
            $org->users()->detach($user);

            return Http::response(array_replace($this->workerSite(), ['status' => 'ready']));
        });
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $this->post("/user/organizations/{$org->id}/sites/{$site->id}/refresh")->assertNotFound();
        $this->assertSame('provisioning', $site->developmentEnvironment->status);
    }

    public function test_stale_refresh_cannot_overwrite_a_newer_result(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(function ($request) use (&$site) {
            if ($request->method() === 'POST') {
                return Http::response($this->workerSite(), 202);
            }
            $site->developmentEnvironment()->update(['status' => 'stopped', 'status_revision' => 1]);

            return Http::response(array_replace($this->workerSite(), ['status' => 'ready']));
        });
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $this->post("/user/organizations/{$org->id}/sites/{$site->id}/refresh")->assertStatus(409);
        $this->assertSame('stopped', $site->developmentEnvironment->status);
    }

    public function test_stale_creation_response_cannot_confirm_a_replacement_reservation(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(function () use ($org, $domain, $worker) {
            $original = $org->sites()->firstOrFail();
            $original->developmentEnvironment()->delete();
            $original->deleteOrFail();
            $replacement = $org->sites()->make(['slug' => 'example', 'title' => 'Replacement']);
            $replacement->organization_domain_id = $domain->id;
            $replacement->saveOrFail();
            $replacement->environments()->create([
                'name' => 'development', 'worker_site_slug' => 'example',
                'worker_connection_id' => $worker->id, 'status' => 'provisioning', 'worker_claim_confirmed' => false,
            ]);

            return Http::response($this->workerSite(), 202);
        });
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertNotFound();
        $replacement = $org->sites()->firstOrFail();
        $this->assertSame('Replacement', $replacement->title);
        $this->assertFalse($replacement->developmentEnvironment->worker_claim_confirmed);
    }

    public function test_confirmed_user_site_can_be_deleted_without_removing_domain(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(fn ($request) => $request->method() === 'POST'
            ? Http::response($this->workerSite(), 202) : Http::response(['status' => 'deleted']));
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $path = "/user/organizations/{$org->id}/sites/{$site->id}";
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
        $this->dns($domain);
        $deletionCalls = 0;
        Http::fake(function ($request) use (&$deletionCalls) {
            if ($request->method() === 'POST') {
                return Http::response($this->workerSite(), 202);
            }
            $deletionCalls++;
            throw new ConnectionException('timeout');
        });
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $path = "/user/organizations/{$org->id}/sites/{$site->id}";
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertTrue($site->developmentEnvironment->fresh()->worker_deletion_pending);
        $this->delete($path, ['confirmation' => 'example'])->assertStatus(409);
        $this->post("$path/refresh")->assertNotFound();
        $this->delete("/user/organizations/{$org->id}/domains/{$domain->id}")->assertSessionHasErrors('domain');
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->post("/management/organizations/{$org->id}/sites/{$site->id}/release-reservation", ['confirmation' => 'example', 'inspected' => 1])
            ->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseCount('sites', 0);
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        $this->assertSame(1, $deletionCalls);
    }

    public function test_cloudflare_reservation_blocks_site_deletion(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'creating',
        ]);
        $this->delete("/user/organizations/{$org->id}/sites/{$site->id}", ['confirmation' => 'example'])->assertSessionHasErrors('site');
        $this->assertFalse($site->developmentEnvironment->worker_deletion_pending);
        Http::assertSentCount(1);
    }

    public function test_user_can_stop_remove_and_start_confirmed_site_containers(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(function ($request) {
            $status = match (basename($request->url())) {
                'stop' => 'stopped',
                'remove' => 'removed',
                'start' => 'ready',
                default => 'provisioning',
            };

            return Http::response(array_replace($this->workerSite(), ['status' => $status]), $status === 'provisioning' ? 202 : 200);
        });
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $site->developmentEnvironment()->update(['status' => 'ready']);
        $path = "/user/organizations/{$org->id}/sites/{$site->id}/lifecycle";
        foreach (['stop' => 'stopped', 'remove' => 'removed', 'start' => 'ready'] as $action => $status) {
            $this->post($path, ['action' => $action])->assertRedirect()->assertSessionHas('status');
            $environment = $site->developmentEnvironment->fresh();
            $this->assertSame($status, $environment->status);
            $this->assertNull($environment->worker_action_pending);
        }
        Http::assertSentCount(4);
    }

    public function test_uncertain_user_action_requires_management_review_and_refresh(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/stop')) {
                throw new ConnectionException('timeout');
            }

            return Http::response($this->workerSite(), $request->method() === 'POST' ? 202 : 200);
        });
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $site->developmentEnvironment()->update(['status' => 'ready']);
        $base = "/user/organizations/{$org->id}/sites/{$site->id}";
        $this->post("$base/lifecycle", ['action' => 'stop'])->assertSessionHasErrors('worker');
        $this->assertSame('stop', $site->developmentEnvironment->fresh()->worker_action_pending);
        $this->post("$base/lifecycle", ['action' => 'stop'])->assertStatus(409);
        $this->post("$base/refresh")->assertNotFound();
        $this->delete($base, ['confirmation' => 'example'])->assertStatus(409);
        $this->signInManager();
        $release = "/management/organizations/{$org->id}/sites/{$site->id}/release-action";
        $this->post($release, ['confirmation' => 'example', 'inspected' => 1])->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post($release, ['confirmation' => 'example'])->assertSessionHasErrors('inspected');
        $this->post($release, ['confirmation' => 'wrong', 'inspected' => 1])->assertSessionHasErrors('confirmation');
        $this->post($release, ['confirmation' => 'example', 'inspected' => 1])->assertSessionHas('status');
        $this->assertSame('unknown', $site->developmentEnvironment->fresh()->status);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("$base/lifecycle", ['action' => 'stop'])->assertStatus(409);
        $this->delete($base, ['confirmation' => 'example'])->assertStatus(409);
        $this->post("$base/refresh")->assertSessionHas('status');
        $this->assertSame('provisioning', $site->developmentEnvironment->fresh()->status);
    }

    public function test_user_action_rechecks_access_and_rejects_stale_or_invalid_worker_responses(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        $scenario = 'create';
        Http::fake(function () use (&$scenario, &$site, $org, $user) {
            if ($scenario === 'create') {
                return Http::response($this->workerSite(), 202);
            }
            if ($scenario === 'stale') {
                $site->developmentEnvironment()->update(['status_revision' => 99]);
            } elseif ($scenario === 'revoked') {
                $org->users()->detach($user);
            }

            return Http::response(array_replace($this->workerSite(), [
                'status' => 'stopped',
                'url' => $scenario === 'invalid' ? 'https://other.example.test' : 'https://example.test',
            ]));
        });
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $site->developmentEnvironment()->update(['status' => 'ready']);
        $path = "/user/organizations/{$org->id}/sites/{$site->id}/lifecycle";
        $viewer = User::factory()->create();
        $org->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer, 'web')->post($path, ['action' => 'stop'])->assertForbidden();
        $this->actingAs($user, 'web');
        $scenario = 'invalid';
        $this->post($path, ['action' => 'stop'])->assertSessionHasErrors('worker');
        $this->assertSame('stop', $site->developmentEnvironment->fresh()->worker_action_pending);
        $site->developmentEnvironment()->update(['worker_action_pending' => null]);
        $scenario = 'stale';
        $this->post($path, ['action' => 'stop'])->assertStatus(409);
        $this->assertSame('ready', $site->developmentEnvironment->fresh()->status);
        $site->developmentEnvironment()->update(['worker_action_pending' => null]);
        $scenario = 'revoked';
        $this->post($path, ['action' => 'stop'])->assertNotFound();
        $this->assertSame('stop', $site->developmentEnvironment->fresh()->worker_action_pending);
    }

    public function test_user_action_requires_feature_membership_mfa_and_user_password(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
        Http::fake(['worker.example/*' => Http::response($this->workerSite(), 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $site->developmentEnvironment()->update(['status' => 'ready']);
        $path = "/user/organizations/{$org->id}/sites/{$site->id}/lifecycle";
        $this->withSession(['user.password_confirmed_at' => 0])->post($path, ['action' => 'stop'])
            ->assertRedirect('/user/confirm-password');
        $this->withSession(['user.password_confirmed_at' => time()]);
        config(['aeris.user_site_provisioning_enabled' => false]);
        $this->post($path, ['action' => 'stop'])->assertNotFound();
        config(['aeris.user_site_provisioning_enabled' => true]);
        $outsider = User::factory()->create();
        $this->actingAs($outsider, 'web')->post($path, ['action' => 'stop'])->assertNotFound();
        $org->update(['require_mfa' => true]);
        $this->actingAs($user, 'web')->post($path, ['action' => 'stop'])->assertForbidden();
        $this->assertNull($site->developmentEnvironment->fresh()->worker_action_pending);
        Http::assertSentCount(1);
    }

    public function test_old_user_action_response_cannot_confirm_a_replacement_action(): void
    {
        [$user, $org, $domain, $worker] = $this->fixture();
        $this->dns($domain);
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
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$org->id}/sites", $this->input($domain, $worker))->assertRedirect();
        $site = $org->sites()->firstOrFail();
        $site->developmentEnvironment()->update(['status' => 'ready']);
        $this->post("/user/organizations/{$org->id}/sites/{$site->id}/lifecycle", ['action' => 'stop'])->assertStatus(409);
        $this->assertSame('stop', $site->developmentEnvironment->fresh()->worker_action_pending);
        $this->assertSame('ready', $site->developmentEnvironment->fresh()->status);
    }

    private function fixture(): array
    {
        $user = User::factory()->create();
        $org = Organization::create(['name' => 'Example', 'slug' => 'example-org']);
        $org->users()->attach($user, ['role' => 'owner']);
        $domain = $org->domains()->create(['hostname' => 'example.test', 'verification_token' => str_repeat('a', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => 'example.test'])->saveOrFail();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);

        return [$user, $org, $domain, $worker];
    }

    private function dns(OrganizationDomain $domain, int $times = 1): void
    {
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->times($times)->with('_aeris-verification.'.$domain->hostname)
            ->andReturn(['aeris-domain-verification='.$domain->verification_token]);
        $this->app->instance(DomainDns::class, $dns);
    }

    private function input(OrganizationDomain $domain, WorkerConnection $worker): array
    {
        return [
            'slug' => 'example', 'title' => 'Example', 'domain_id' => $domain->id,
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ];
    }

    private function workerSite(): array
    {
        return ['slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'https://example.test', 'status' => 'provisioning'];
    }
}
