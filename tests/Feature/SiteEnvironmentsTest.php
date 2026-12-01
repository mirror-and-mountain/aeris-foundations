<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use MM\Aeris\Jobs\ReconcileSiteEnvironment;
use MM\Aeris\Jobs\RotateSiteSshKey;
use MM\Aeris\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Livewire\SiteList;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteAddressClaim;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteSshCredential;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\AerisWorker;
use MM\Aeris\Services\DomainDns;
use MM\Aeris\Services\SiteEnvironmentOperations;
use MM\Aeris\Services\SiteEnvironmentSync;
use MM\Aeris\Services\SiteSshKeys;
use Mockery;
use RuntimeException;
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
            'aeris.organizations_enabled' => true,
            'aeris.users_enabled' => true,
        ]);
        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_new_environment_copies_only_the_theme_on_the_existing_worker_and_is_not_imported_as_a_separate_site(): void
    {
        $site = $this->site();
        $childResult = null;
        Http::fake(function ($request) use (&$childResult) {
            if ($request->method() === 'POST') {
                $this->assertSame('site', $request['theme_source']);
                $this->assertSame('example', $request['source_site_slug']);
                $this->assertSame('example', $request['theme_slug']);
                $this->assertTrue($request['auto_port']);
                $childResult = [
                    'slug' => $request['slug'], 'theme_slug' => 'example', 'source_site_slug' => 'example',
                    'environment' => 'staging', 'title' => 'Example', 'port' => 45679,
                    'url' => 'http://localhost:45679', 'status' => 'provisioning', 'error' => null,
                ];

                return Http::response($childResult, 202);
            }

            return Http::response([$this->workerSite(), $childResult]);
        });
        $this->post("/management/sites/{$site->id}/environments", [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertTrue($child->worker_claim_confirmed);
        $this->assertNull($child->worker_connection_id);
        $this->assertSame(45679, $child->port);
        Queue::assertPushed(ReconcileSiteEnvironment::class, fn ($job) => $job->siteId === $site->id && $job->environmentId === $child->id);

        Livewire::test(SiteList::class)->assertHasNoErrors();
        $this->assertDatabaseCount('sites', 1);
        $this->assertDatabaseCount('site_environments', 2);
    }

    public function test_ssh_enrollment_uses_public_keys_and_the_assigned_worker_only(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $key = 'ssh-ed25519 '.base64_encode(str_repeat('x', 64)).' example';
        Http::fake(['127.0.0.1:8081/v1/sites/example/ssh/automation' => function ($request) {
            return Http::response($this->sshStatus(true) + ['automation_fingerprint' => SiteSshCredential::firstOrFail()->fingerprint]);
        }, '127.0.0.1:8081/v1/sites/example/ssh' => Http::response([
            'enabled' => true, 'port' => 45680, 'username' => 'www-data', 'path' => '/var/www/html/public',
            'host_key' => 'ssh-ed25519 host-public-key', 'fingerprints' => ['SHA256:public-fingerprint'],
        ])]);
        $this->get("/management/sites/{$site->id}/environments")->assertRedirect("/management/sites/{$site->id}");
        $this->get("/management/sites/{$site->id}")->assertOk()
            ->assertSee('Change site address')->assertSee('Managed synchronization policy')->assertSee('SSH settings')->assertDontSee('name="public_keys"', false);
        $this->get("/management/sites/{$site->id}/environments/{$environment->id}/ssh")->assertOk()
            ->assertSee('Breadcrumb')->assertSee('Development SSH settings')->assertSee('name="public_keys"', false);
        $this->put("/management/sites/{$site->id}/environments/{$environment->id}/ssh", ['public_keys' => $key])
            ->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/ssh') && $request['public_keys'] === [$key] && $request['port'] === 0);
        $this->assertStringNotContainsString($key, $environment->fresh()->toJson());
    }

    public function test_domain_change_verifies_ownership_updates_only_the_address_and_retains_the_old_hostname_claim(): void
    {
        [$site, $user, $domain] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $this->dns($domain);
        Http::fake(['worker.example/v1/sites/example/address' => Http::response(array_replace($this->workerSite(), ['url' => 'https://www.user.example']))]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->put("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/address", [
            'expected_url' => $environment->url, 'public_url' => 'https://www.user.example',
            'confirmation' => 'www.user.example', 'routing_ready' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $environment->refresh();
        $this->assertSame('https://www.user.example', $environment->url);
        $this->assertSame(18082, $environment->port);
        $this->assertSame('example', $environment->worker_site_slug);
        $this->assertNull($environment->worker_action_pending);
        $this->assertNull($environment->pending_url);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => 'dev.example.vanity.example', 'site_environment_id' => $environment->id]);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => 'www.user.example', 'site_environment_id' => $environment->id]);
        $this->delete("/user/organizations/{$site->organization_id}/domains/{$domain->id}")->assertSessionHasErrors('domain');
    }

    public function test_lost_address_response_retains_the_reservation_and_can_be_confirmed_without_repeating_the_mutation(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake(['127.0.0.1:8081/v1/sites/example/address' => fn () => throw new ConnectionException('timeout')]);
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/address";
        $this->put($path, [
            'expected_url' => $environment->url, 'public_url' => 'https://custom.example',
            'confirmation' => 'custom.example', 'routing_ready' => '1',
        ])->assertSessionHasErrors('address');
        $environment->refresh();
        $this->assertSame('address', $environment->worker_action_pending);
        $this->assertSame('https://custom.example', $environment->pending_url);
        $this->assertSame('https://dev.example.vanity.example', $environment->url);
        Http::fake(['127.0.0.1:8081/v1/sites/example' => Http::response(array_replace($this->workerSite(), ['url' => 'https://custom.example']))]);
        $this->post($path.'/reconcile')->assertRedirect()->assertSessionHas('status');
        $this->assertSame('https://custom.example', $environment->fresh()->url);
        $this->assertNull($environment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/address'));
    }

    public function test_environment_mutations_are_scoped_and_users_cannot_select_another_worker(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments";
        $this->post($path, [
            'name' => 'staging', 'worker_connection_id' => 999, 'admin_user' => 'admin',
            'admin_email' => 'admin@example.test', 'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertSessionHasErrors('worker_connection_id');
        $other = Site::create(['title' => 'Other', 'slug' => 'other']);
        $otherEnvironment = $other->environments()->create(['name' => 'development', 'worker_site_slug' => 'other', 'status' => 'ready']);
        $this->put($path."/{$otherEnvironment->id}/ssh", ['public_keys' => 'ssh-ed25519 example'])->assertNotFound();
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'viewer']);
        $this->put($path."/{$environment->id}/address", [])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_safe_forward_policy_is_applied_after_provisioning_without_synchronizing_data(): void
    {
        $site = $this->site();
        $site->forceFill(['sync_templates' => SiteEnvironmentOperations::defaultTemplates()])->saveOrFail();
        Http::fake([
            '127.0.0.1:8081/v1/sites/example' => Http::response($this->workerSite()),
            '127.0.0.1:8081/v1/sites/example/environment-config' => Http::response([
                'configured' => true, 'environments' => ['development'], 'pending' => [],
            ]),
        ]);
        (new ReconcileSiteEnvironment($site->id, $site->developmentEnvironment->id))->handle(app(SiteEnvironmentOperations::class));
        $this->assertNotNull($site->fresh()->sync_applied_at);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request['sync_templates']['development_to_staging'] === ['theme' => true]
            && $request['sync_templates']['staging_to_production'] === ['theme' => true]);
        Http::assertSentCount(2);
    }

    public function test_operator_recovers_a_completed_lifecycle_without_repeating_the_mutation(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'stop']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([array_replace($this->workerSite(), ['status' => 'stopped'])])]);
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertSame('stopped', $environment->fresh()->status);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
        Http::assertSentCount(1);
    }

    public function test_operator_only_releases_an_inspected_missing_child_and_preserves_a_worker_owned_reservation(): void
    {
        $site = $this->site();
        $child = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_claim_confirmed' => false, 'status' => 'unknown']);
        Http::fakeSequence()->push([$this->workerSite()])->push([
            array_replace($this->workerSite(), ['slug' => 'example-stage']),
        ]);
        $this->post("/management/sites/{$site->id}/environments/{$child->id}/recover",
            ['confirmation' => 'example-stage', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($child);
        $child = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_claim_confirmed' => false, 'status' => 'unknown']);
        $this->post("/management/sites/{$site->id}/environments/{$child->id}/recover",
            ['confirmation' => 'example-stage', 'inspected' => '1'])->assertRedirect()->assertSessionHasErrors('recovery');
        $this->assertModelExists($child);
        Http::assertSentCount(2);
    }

    public function test_managed_jobs_reject_visibility_timeouts_that_could_duplicate_long_worker_operations(): void
    {
        config(['queue.connections.database.retry_after' => 180]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('retry_after must exceed 180');
        (new ReconcileSiteEnvironment(1, 1))->onConnection('database')->handle(app(SiteEnvironmentOperations::class));
    }

    public function test_local_site_deletion_retains_its_pending_fence_on_timeout_and_recovers_verified_absence(): void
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
        $this->delete("/management/sites/{$site->id}", ['confirmation' => 'example'])
            ->assertRedirect()->assertSessionHasErrors('worker');
        $this->assertTrue($environment->fresh()->worker_deletion_pending);
        $this->post("/management/sites/{$site->id}/environments", [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertStatus(409);
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect('/management/sites')->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        $this->assertModelMissing($environment);
    }

    public function test_operator_can_release_an_inspected_vanity_only_organization_reservation_without_a_domain_record(): void
    {
        [$site] = $this->organizationSite();
        $site->developmentEnvironment->update(['worker_claim_confirmed' => false]);
        $this->post("/management/organizations/{$site->organization_id}/sites/{$site->id}/release-reservation",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        Http::assertNothingSent();
    }

    public function test_null_managed_identity_metadata_is_not_accepted_as_an_ordinary_site(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite() + ['source_site_slug' => null]])]);
        $this->expectException(RuntimeException::class);
        app(AerisWorker::class)->sites();
    }

    public function test_collection_navigation_has_contextual_actions_and_separate_creation_and_ssh_pages(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite()])]);
        $this->get('/management/sites')->assertOk()->assertDontSee('Stop containers')->assertDontSee('Update site information')
            ->assertSee('Staging');
        $this->get("/management/sites/{$site->id}")->assertOk()->assertDontSee('<h2>Site record</h2>', false)
            ->assertSee("environments/{$child->id}/information")->assertSee("environments/{$child->id}/ssh")
            ->assertSee('aria-label="Stop containers: Staging"', false)
            ->assertSee('aria-label="SSH settings: Staging"', false)
            ->assertSee('name="action" value="stop"', false)
            ->assertSee('Stopping containers…')->assertSee('Refreshing worker status…')
            ->assertSee('<dialog', false)->assertSee('Edit synchronization rules')
            ->assertSee('Managed synchronization policy')->assertDontSee('name="public_keys"', false)
            ->assertDontSee('name="admin_user"', false);
        $this->get("/management/sites/{$site->id}/environments/create")->assertOk()->assertSee('Breadcrumb')
            ->assertSee('name="admin_user"', false)->assertDontSee('name="public_keys"', false)
            ->assertDontSee('<option value="staging"', false)->assertSee('<option value="production"', false);
    }

    public function test_invalid_policy_is_retained_and_the_editor_reopens_for_correction(): void
    {
        $site = $this->site();
        $path = "/management/sites/{$site->id}";
        $invalid = '{"staging_to_production":{"theme":"invalid"}}';
        $this->from($path)->put("{$path}/environments/sync", ['sync_templates' => $invalid])
            ->assertRedirect($path)->assertSessionHasErrors('sync_templates')->assertSessionHasInput('sync_templates', $invalid);
        $this->get($path)->assertOk()->assertSee('syncPolicyEditor(true)', false)->assertSee(e($invalid), false);
        Http::assertNothingSent();
    }

    public function test_worker_policy_failure_reopens_the_editor_with_the_worker_error(): void
    {
        $site = $this->site();
        $path = "/management/sites/{$site->id}";
        $policy = '{"development_to_staging":{"theme":true}}';
        Http::fake(['127.0.0.1:8081/v1/sites/example/environment-config' => Http::response([], 500)]);
        $this->from($path)->put("{$path}/environments/sync", ['sync_templates' => $policy])
            ->assertRedirect($path)->assertSessionHasErrors('sync_templates')->assertSessionHasInput('sync_templates', $policy);
        $this->get($path)->assertOk()->assertSee('syncPolicyEditor(true)', false)
            ->assertSee('The worker operation failed.')->assertSee(e($policy), false);
    }

    public function test_information_updates_the_selected_environment_without_renaming_its_collection(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake(['127.0.0.1:8081/v1/sites/example-stage/refresh-wordpress' => Http::response(array_replace($this->workerSite(), [
            'slug' => 'example-stage', 'title' => 'Staging WordPress title', 'url' => 'https://updated-stage.vanity.example', 'port' => 18083,
        ]))]);
        $this->post("/management/sites/{$site->id}/environments/{$child->id}/information")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Example', $site->fresh()->title);
        $this->assertSame('Staging WordPress title', $child->fresh()->title);
        $this->assertSame('https://updated-stage.vanity.example', $child->fresh()->url);
        $this->assertSame(18083, $child->fresh()->port);
        Http::assertSentCount(1);
    }

    public function test_automation_keys_are_encrypted_hidden_and_rotated_without_enabling_ssh(): void
    {
        $this->freezeTime();
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake(['127.0.0.1:8081/v1/sites/example/ssh/automation' => function ($request) {
            $this->assertFalse($request['enable']);
            $this->assertStringStartsWith('ssh-ed25519 ', $request['public_key']);
            $this->assertArrayNotHasKey('private_key', $request->data());

            return Http::response($this->sshStatus() + ['automation_fingerprint' => SiteSshCredential::firstOrFail()->fingerprint]);
        }]);
        $credential = app(SiteSshKeys::class)->ensure($environment);
        $raw = $credential->getRawOriginal('private_key');
        $this->assertFalse(hash_equals($raw, $credential->private_key));
        $this->assertFalse(str_contains($raw, 'OPENSSH'));
        $this->assertTrue(str_contains($credential->private_key, 'OPENSSH PRIVATE KEY'));
        $this->assertArrayNotHasKey('private_key', $credential->toArray());
        $this->assertSame(now()->addDays(30)->toDateTimeString(), $credential->rotate_after->toDateTimeString());
        $fingerprint = $credential->fingerprint;
        $credential->update(['rotate_after' => now()->subSecond()]);
        (new RotateSiteSshKey($environment->id))->handle(app(SiteSshKeys::class));
        $this->assertNotSame($fingerprint, $credential->fresh()->fingerprint);
        $this->assertSame(now()->addDays(30)->toDateTimeString(), $credential->fresh()->rotate_after->toDateTimeString());
        Http::assertSentCount(2);
    }

    public function test_unknown_key_installation_reuses_the_encrypted_pending_identity(): void
    {
        $site = $this->site();
        $fail = true;
        Http::fake(function () use (&$fail) {
            if ($fail) {
                $fail = false;
                throw new ConnectionException('Unknown key installation outcome');
            }

            return Http::response($this->sshStatus() + ['automation_fingerprint' => SiteSshCredential::firstOrFail()->fingerprint]);
        });
        try {
            app(SiteSshKeys::class)->ensure($site->developmentEnvironment);
            $this->fail('Expected unconfirmed installation.');
        } catch (RuntimeException) {
            $credential = SiteSshCredential::firstOrFail();
            $this->assertSame('pending', $credential->state);
        }
        $fingerprint = $credential->fingerprint;
        app(SiteSshKeys::class)->ensure($site->developmentEnvironment, rotate: true);
        $this->assertSame($fingerprint, $credential->fresh()->fingerprint);
        $this->assertSame('ready', $credential->fresh()->state);
    }

    public function test_portal_sync_requires_temporary_ssh_consent_then_tracks_one_worker_operation(): void
    {
        $site = $this->site();
        $this->stage($site);
        $site->forceFill(['sync_templates' => SiteEnvironmentOperations::defaultTemplates(), 'sync_applied_at' => now()])->saveOrFail();
        $starts = 0;
        Http::fake(function ($request) use (&$starts) {
            if (str_ends_with($request->url(), '/ssh/automation')) {
                $this->assertFalse($request['enable']);

                return Http::response($this->sshStatus() + ['automation_fingerprint' => SiteSshCredential::firstOrFail()->fingerprint]);
            }
            if (str_ends_with($request->url(), '/environment-sync')) {
                $starts++;
                $this->assertTrue($request['temporary_ssh']);
                $this->assertTrue(str_contains($request['private_key'], 'OPENSSH PRIVATE KEY'));

                return Http::response(['operation_id' => $request['operation_id'], 'state' => 'running', 'error' => null, 'ssh_restored' => false], 202);
            }
            if (str_contains($request->url(), '/environment-sync/')) {
                return Http::response(['operation_id' => SiteSyncRun::firstOrFail()->id, 'state' => 'succeeded', 'error' => null, 'ssh_restored' => true]);
            }

            return Http::response($this->sshStatus());
        });
        $path = "/management/sites/{$site->id}/environments/sync/run";
        $this->post($path, ['source' => 'development', 'destination' => 'staging'])->assertSessionHasErrors('temporary_ssh');
        $this->assertDatabaseCount('site_sync_runs', 0);
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'temporary_ssh' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        Queue::assertPushed(RunSiteEnvironmentSync::class, fn ($job) => $job->runId === $run->id);
        $sync = app(SiteEnvironmentSync::class);
        $this->assertSame('running', $sync->reconcile($run)->state);
        $this->assertSame('succeeded', $sync->reconcile($run->fresh())->state);
        $this->assertTrue($run->fresh()->ssh_restored);
        $this->assertSame(1, $starts);
        $this->assertFalse(str_contains(serialize(new RunSiteEnvironmentSync($run->id)), SiteSshCredential::firstOrFail()->private_key));
    }

    public function test_production_requires_confirmation_and_unresolved_syncs_block_policy_changes(): void
    {
        $site = $this->site();
        $this->post("/management/sites/{$site->id}/environments/sync/run",
            ['source' => 'staging', 'destination' => 'production', 'temporary_ssh' => '1'])->assertSessionHasErrors('production_confirmation');
        Http::assertNothingSent();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);
        (new RunSiteEnvironmentSync($run->id))->failed(new RuntimeException('Lost monitoring'));
        $this->assertSame('unknown', $run->fresh()->state);
        $this->put("/management/sites/{$site->id}/environments/sync", [
            'sync_templates' => json_encode(SiteEnvironmentOperations::defaultTemplates()),
        ])->assertSessionHasErrors('sync_templates');
        Http::assertNothingSent();
    }

    public function test_disabling_ssh_cancels_queued_sync_without_ever_enabling_ssh(): void
    {
        $site = $this->site();
        $this->stage($site);
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'temporary_ssh' => true]);
        Http::fake([
            '127.0.0.1:8081/v1/sites/example/ssh' => Http::response(['enabled' => false]),
            "127.0.0.1:8081/v1/sites/example/environment-sync/{$run->id}/cancel" => Http::response(['operation_id' => $run->id, 'state' => 'failed', 'error' => 'Cancelled.', 'ssh_restored' => true]),
            "127.0.0.1:8081/v1/sites/example/environment-sync/{$run->id}" => Http::response(['operation_id' => $run->id, 'state' => 'failed', 'error' => 'Cancelled.', 'ssh_restored' => true]),
        ]);
        $this->delete("/management/sites/{$site->id}/environments/{$site->developmentEnvironment->id}/ssh")
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('failed', $run->fresh()->state);
        $this->assertTrue($run->fresh()->cancel_requested);
        $this->assertTrue($run->fresh()->ssh_restored);
        (new RunSiteEnvironmentSync($run->id))->handle(app(SiteEnvironmentSync::class));
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync') || $request->method() === 'PUT');
    }

    public function test_unrestored_sync_requires_restore_only_reconciliation_and_blocks_other_mutations(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'running']);
        Http::fake(function ($request) use ($run) {
            return Http::response(['operation_id' => $run->id, 'state' => 'failed', 'error' => 'Sync interrupted.',
                'ssh_restored' => str_ends_with($request->url(), '/restore')]);
        });
        $sync = app(SiteEnvironmentSync::class);
        $this->assertSame('unknown', $sync->reconcile($run)->state);
        $this->post("/management/sites/{$site->id}/environments/{$child->id}/lifecycle", ['action' => 'stop'])->assertStatus(409);
        $this->post("/management/sites/{$site->id}/environments/sync/{$run->id}/reconcile", ['restore_ssh' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('failed', $run->fresh()->state);
        $this->assertTrue($run->fresh()->ssh_restored);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync'));
    }

    private function stage(Site $site): SiteEnvironment
    {
        return $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'status' => 'ready', 'worker_claim_confirmed' => true, 'port' => 18083, 'url' => 'https://stage.vanity.example']);
    }

    private function sshStatus(bool $enabled = false): array
    {
        return ['enabled' => $enabled, 'port' => 45680, 'username' => 'www-data', 'path' => '/var/www/html/public',
            'host_key' => 'ssh-ed25519 host-public-key', 'fingerprints' => []];
    }

    private function site(): Site
    {
        $site = Site::create(['title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'example', 'worker_claim_confirmed' => true,
            'status' => 'ready', 'port' => 18082, 'url' => 'https://dev.example.vanity.example',
        ]);
        SiteAddressClaim::create(['hostname' => 'dev.example.vanity.example', 'site_environment_id' => $environment->id]);

        return $site;
    }

    private function organizationSite(): array
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'User', 'slug' => 'user']);
        $site->forceFill(['organization_id' => $organization->id])->saveOrFail();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('s', 32)]);
        $site->developmentEnvironment->update(['worker_connection_id' => $worker->id]);
        $user = User::factory()->create();
        $user->organizations()->attach($organization, ['role' => 'owner']);
        $domain = $organization->domains()->create(['hostname' => 'user.example', 'verification_token' => str_repeat('v', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $domain->hostname])->saveOrFail();

        return [$site->fresh(), $user, $domain];
    }

    private function workerSite(): array
    {
        return [
            'slug' => 'example', 'title' => 'Example', 'port' => 18082,
            'url' => 'https://dev.example.vanity.example', 'status' => 'ready', 'error' => null,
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
