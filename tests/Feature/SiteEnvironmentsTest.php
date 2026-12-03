<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Jobs\ReconcileSiteEnvironment;
use MM\Aeris\Jobs\RotateSiteSshKey;
use MM\Aeris\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Livewire\SiteList;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\Integration;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteAddressClaim;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteSshCredential;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\AerisWorker;
use MM\Aeris\Services\CloudflareRouting;
use MM\Aeris\Services\DomainDns;
use MM\Aeris\Services\SiteBackups;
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
        WorkerConnection::create(['name' => 'Local', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('w', 32)]);
    }

    public function test_backup_requires_downtime_confirmation_and_transfers_verified_worker_bundle(): void
    {
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $page = $this->get("/management/sites/{$site->id}")->assertOk();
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
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmBackup"]//input[@name="downtime" and @value="1"]')->length);
        Livewire::test(SiteList::class)->assertSee('href="'.route('sites.show', $site).'#environment-'.$environment->id.'"', false)
            ->assertSee('href="'.route('workers.show', $environment->worker_connection_id).'"', false);
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/backup";
        $this->post($path)->assertSessionHasErrors('downtime');
        $this->assertDatabaseCount('site_backups', 0);
        $this->post($path, ['downtime' => '1'])->assertSessionHasNoErrors();
        $backup = SiteBackup::firstOrFail();
        $this->assertSame('backup', $environment->fresh()->worker_action_pending);
        $this->get("/management/sites/{$site->id}")->assertOk()->assertSee('Backup queued')->assertSee('Backup in progress');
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
        $this->get("/management/sites/{$site->id}")->assertOk()->assertDontSee('Backup complete.')
            ->assertDontSee('Backup in progress')->assertDontSee('Backup queued.');
    }

    public function test_backup_integrity_failure_keeps_environment_fenced(): void
    {
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])->assertSessionHasNoErrors();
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
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/backup";
        $this->post($path, ['downtime' => '1'])->assertSessionHasErrors('backup');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1050]);
        $this->post($path, ['downtime' => '1'])->assertSessionHasErrors('backup');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertDatabaseCount('site_backups', 0);
    }

    public function test_site_backup_card_lists_all_environments_and_allows_organization_admin_deletion(): void
    {
        Storage::fake('local');
        [$site, $user] = $this->organizationSite();
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'admin']);
        $production = $site->environments()->create(['name' => 'production', 'status' => 'ready', 'worker_site_slug' => 'example-production']);
        $backups = [];
        foreach ([$site->developmentEnvironment, $production] as $environment) {
            $backups[] = SiteBackup::create(['organization_id' => $site->organization_id, 'site_id' => $site->id,
                'site_environment_id' => $environment->id, 'worker_site_slug' => $environment->worker_site_slug,
                'site_slug' => $site->slug, 'environment' => $environment->name, 'state' => 'ready']);
        }
        $otherSite = $site->organization->sites()->create(['slug' => 'other-site', 'title' => 'Other']);
        $other = SiteBackup::create(['organization_id' => $site->organization_id, 'site_id' => $otherSite->id,
            'worker_site_slug' => 'other-site', 'site_slug' => 'other-site', 'environment' => 'development', 'state' => 'ready']);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $page = route('user.organizations.sites.show', [$site->organization_id, $site->id]);
        $delete = $page.'/backups/'.$backups[1]->id;
        $this->get($page)->assertOk()->assertSee('id="backups"', false)
            ->assertSee('Search backups')->assertSee($backups[0]->id)->assertSee($backups[1]->id)
            ->assertDontSee($other->id)->assertSee('action="'.$delete.'"', false);
        $this->delete($page.'/backups/'.$other->id, ['confirmation' => 'delete'])->assertNotFound();
        $production->delete();
        Storage::disk('local')->put('site-backups/'.$backups[1]->id.'.tar.gz', 'private');
        $this->delete($delete, ['confirmation' => 'delete'])->assertRedirect($page.'#backups');
        $this->assertDatabaseMissing('site_backups', ['id' => $backups[1]->id]);
        Storage::disk('local')->assertMissing('site-backups/'.$backups[1]->id.'.tar.gz');
        $this->assertDatabaseHas('site_backups', ['id' => $other->id]);
    }

    public function test_site_backup_deletion_is_denied_to_members_and_unassigned_portal_managers(): void
    {
        [$site, $user] = $this->organizationSite();
        $backup = SiteBackup::create(['organization_id' => $site->organization_id, 'site_id' => $site->id,
            'site_environment_id' => $site->developmentEnvironment->id, 'worker_site_slug' => 'example',
            'site_slug' => $site->slug, 'environment' => 'development', 'state' => 'ready']);
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'member']);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $page = route('user.organizations.sites.show', [$site->organization_id, $site->id]);
        $this->get($page)->assertOk()->assertDontSee('x-ref="confirmDeletion"', false);
        $this->delete($page.'/backups/'.$backup->id, ['confirmation' => 'delete'])->assertForbidden();
        $manager = PortalUser::firstOrFail();
        $manager->update(['role' => PortalRole::OrganizationManager]);
        $this->actingAs($manager, 'management');
        $portalPage = route('organizations.sites.show', [$site->organization_id, $site->id]);
        $this->delete($portalPage.'/backups/'.$backup->id, ['confirmation' => 'delete'])->assertNotFound();
        $manager->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        $this->get($portalPage)->assertOk()->assertSee('action="'.$portalPage.'/backups/'.$backup->id.'"', false);
        $manager->update(['role' => PortalRole::ViewOnly]);
        $this->delete($portalPage.'/backups/'.$backup->id, ['confirmation' => 'delete'])->assertForbidden();
        $this->assertDatabaseHas('site_backups', ['id' => $backup->id]);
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
        $this->assertSame(WorkerConnection::where('name', 'Local')->value('id'), $child->worker_connection_id);
        $this->assertSame(45679, $child->port);
        Queue::assertPushed(ReconcileSiteEnvironment::class, fn ($job) => $job->siteId === $site->id && $job->environmentId === $child->id);

        Livewire::test(SiteList::class)->assertHasNoErrors();
        $this->assertDatabaseCount('sites', 1);
        $this->assertDatabaseCount('site_environments', 2);
    }

    public function test_organization_environment_can_use_worker_localhost_without_cloudflare(): void
    {
        [$site, $user] = $this->organizationSite();
        Http::fake(['worker.example/v1/sites' => fn ($request) => Http::response([
            'slug' => $request['slug'], 'title' => 'Example', 'port' => 45679,
            'url' => 'http://localhost:45679', 'status' => 'provisioning',
        ], 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments", [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertSame('http://localhost:45679', $child->url);
        $this->assertFalse(SiteAddressClaim::where('site_environment_id', $child->id)->exists());
        Http::assertSent(fn ($request) => ! isset($request['public_url']) && $request['managed_ingress'] === false);
    }

    public function test_environment_creation_shows_a_localhost_label_without_automatic_domains(): void
    {
        [$site, $user] = $this->organizationSite();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")->assertOk()
            ->assertSee('http://localhost (port assigned when created)')
            ->assertDontSee('name="public_url"', false)->assertDontSee('https://user.example');
        Http::assertNothingSent();
    }

    public function test_environment_creation_shows_vanity_as_a_label_when_no_custom_domain_is_available(): void
    {
        $site = $this->site();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'settings' => ['automatic_domains' => true, 'base_domain' => 'vanity.example']]);
        $path = "/management/sites/{$site->id}/environments/create";
        $this->get($path)->assertOk()->assertSee('https://stage-example.vanity.example</span>', false)
            ->assertDontSee('name="public_url"', false);
        $this->stage($site);
        $this->get($path)->assertOk()->assertSee('https://example.vanity.example</span>', false)
            ->assertDontSee('name="public_url"', false);
        Http::assertNothingSent();
    }

    public function test_environment_address_dropdown_only_offers_unused_verified_organization_domains(): void
    {
        [$site, $user, $available] = $this->organizationSite();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'settings' => ['automatic_domains' => true, 'base_domain' => 'vanity.example']]);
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
                $other = $site->organization->sites()->create(['slug' => $name, 'title' => $name]);
                $other->environments()->create(['name' => 'development', 'worker_site_slug' => $name, 'status' => 'provisioning',
                    $name === 'assigned' ? 'url' : 'pending_url' => 'https://'.$domain->hostname]);
            }
        }
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $domain = $other->domains()->create(['hostname' => 'foreign.example', 'verification_token' => str_repeat('v', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $domain->hostname])->saveOrFail();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $page = $this->get("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")->assertOk()
            ->assertSee('select name="public_url"', false)->assertDontSee('input name="public_url"', false)
            ->assertSee('value="https://'.$available->hostname.'"', false)
            ->assertSee('https://stage-example.vanity.example</option>', false);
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
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments";
        foreach (['https://unverified.example', 'https://user.example/path', 'https://elsewhere.example'] as $url) {
            $this->post($path, ['name' => 'staging', 'public_url' => $url,
                'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
                'password' => 'example-password', 'password_confirmation' => 'example-password'])
                ->assertSessionHasErrors('public_url');
        }
        $this->assertDatabaseCount('site_environments', 1);
        Http::assertNothingSent();
    }

    public function test_environment_creation_uses_the_selected_verified_custom_address(): void
    {
        [$site, $user, $domain] = $this->organizationSite();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'settings' => ['automatic_domains' => true, 'base_domain' => 'vanity.example']]);
        $this->dns($domain);
        Http::fake(['worker.example/v1/sites' => fn ($request) => Http::response([
            'slug' => $request['slug'], 'title' => 'Example', 'port' => 45679,
            'url' => $request['public_url'], 'status' => 'provisioning',
        ], 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments", [
            'name' => 'staging', 'public_url' => 'https://'.$domain->hostname,
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertSame('https://'.$domain->hostname, $child->url);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => $domain->hostname, 'site_environment_id' => $child->id]);
        Http::assertSent(fn ($request) => $request['public_url'] === 'https://'.$domain->hostname && $request['managed_ingress'] === false);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.cloudflare.com'));
    }

    public function test_environment_creation_defaults_to_the_selected_environments_vanity_address(): void
    {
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
            'slug' => $request['slug'], 'title' => 'Example', 'port' => 45679,
            'url' => $request['public_url'], 'status' => 'provisioning',
        ], 202)]);
        $this->post("/management/sites/{$site->id}/environments", [
            'name' => 'production', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request['public_url'] === 'https://example.vanity.example' && $request['managed_ingress'] === true);
    }

    public function test_invalid_vanity_configuration_disables_creation_instead_of_showing_localhost(): void
    {
        $site = $this->site();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'settings' => ['automatic_domains' => true, 'base_domain' => 'invalid_domain']]);
        $this->get("/management/sites/{$site->id}/environments/create")->assertOk()
            ->assertSee('Site address: unavailable')->assertSee('<fieldset disabled>', false)
            ->assertDontSee('Start development')->assertDontSee('http://localhost (port assigned when created)</span>', false);
        Http::assertNothingSent();
    }

    public function test_environment_removal_controls_only_offer_confirmed_permanent_deletion(): void
    {
        [$site, $user] = $this->organizationSite();
        config(['aeris.user_site_provisioning_enabled' => true]);
        $managementPath = "/management/organizations/{$site->organization_id}/sites/{$site->id}";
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

        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->get("/user/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('Type example to confirm')->assertSee('Delete environment')
            ->assertDontSee('Remove containers (keep data)');
    }

    public function test_local_portal_can_rotate_automation_key_without_enabling_ssh(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake(['127.0.0.1:8081/v1/sites/example/ssh/automation' => function ($request) {
            $this->assertFalse($request['enable']);

            return Http::response($this->sshStatus() + ['automation_fingerprint' => SiteSshCredential::firstOrFail()->fingerprint]);
        }]);
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/ssh";
        $this->get("/management/sites/{$site->id}")->assertOk()
            ->assertSee('Rotate automation key')->assertDontSee('SSH settings')->assertDontSee('name="public_keys"', false);
        $this->get($path)->assertNotFound();
        $this->put($path, ['public_keys' => 'ssh-ed25519 example'])->assertNotFound();
        $this->delete($path)->assertNotFound();
        $this->post($path.'/rotate')->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSentCount(1);
        $this->assertSame('ready', SiteSshCredential::firstOrFail()->state);
        SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'queued']);
        $this->get("/management/sites/{$site->id}")->assertSee('disabled>Rotate automation key', false);
        $this->post($path.'/rotate')->assertRedirect()->assertSessionHasErrors('ssh');
        Http::assertSentCount(1);
    }

    public function test_organization_owner_can_create_an_administrator_only_in_the_selected_environment(): void
    {
        [$site, $user] = $this->organizationSite();
        $child = $this->stage($site);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$child->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        Http::fake(['worker.example/v1/sites/example-stage/wordpress-administrators' => Http::response(['status' => 'created'], 201)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('aria-label="Add WordPress administrator: Staging"', false);
        $this->get("$path/create")->assertOk()->assertSee('Example / Staging')->assertSee('full control')
            ->assertSee('name="password_confirmation"', false);
        $this->post($path, $credentials)->assertRedirect("/user/organizations/{$site->organization_id}/sites/{$site->id}#environment-{$child->id}")
            ->assertSessionHas('status')->assertSessionHasNoErrors();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/sites/example-stage/wordpress-administrators')
            && $request['username'] === $credentials['username'] && $request['email'] === $credentials['email']
            && $request['password'] === $credentials['password'] && ! isset($request['password_confirmation']));
        $this->assertStringNotContainsString($credentials['password'], $child->fresh()->toJson());
    }

    public function test_administrator_creation_checks_access_status_and_feature_flag(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'viewer']);
        $this->get("$path/create")->assertForbidden();
        $this->post($path, $credentials)->assertForbidden();
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'admin']);
        config(['aeris.user_site_provisioning_enabled' => false]);
        $this->get("$path/create")->assertNotFound();
        $this->post($path, $credentials)->assertNotFound();
        config(['aeris.user_site_provisioning_enabled' => true]);
        $other = Site::create(['title' => 'Other', 'slug' => 'other']);
        $otherEnvironment = $other->environments()->create(['name' => 'development', 'worker_site_slug' => 'other', 'status' => 'ready']);
        $this->post("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$otherEnvironment->id}/wordpress-administrators", $credentials)->assertNotFound();
        $environment->update(['status' => 'stopped']);
        $this->get("$path/create")->assertSee('Start this environment');
        $this->post($path, $credentials)->assertStatus(409);
        $environment->update(['status' => 'ready', 'worker_action_pending' => 'stop']);
        $this->post($path, $credentials)->assertStatus(409);
        $environment->update(['worker_action_pending' => null]);
        SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'running']);
        $this->get("$path/create")->assertSee('synchronization to finish');
        $this->post($path, $credentials)->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_administrator_creation_never_repopulates_passwords_and_reports_uncertain_or_duplicate_results(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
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
            ->assertSessionHasErrors(['wordpress_admin' => 'We could not confirm whether the administrator was created. Check WordPress before trying again, or contact your portal administrator for help.']);
        $this->from("$path/create")->post($path, $credentials)->assertRedirect()
            ->assertSessionHasErrors(['wordpress_admin' => 'We could not confirm whether the administrator was created. Check WordPress before trying again, or contact your portal administrator for help.'])
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->from("$path/create")->post($path, array_replace($credentials, ['password_confirmation' => 'different']))->assertSessionHasErrors('password')
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
    }

    public function test_portal_site_managers_are_scoped_for_wordpress_administrator_creation(): void
    {
        [$site] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $path = "/management/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        $manager = PortalUser::create(['name' => 'Assigned', 'email' => 'assigned@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        Http::fake(['worker.example/*' => Http::response(['status' => 'created'], 201)]);
        $this->actingAs($manager, 'management')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("$path/create")->assertOk();
        $this->post($path, $credentials)->assertRedirect()->assertSessionHasNoErrors();
        $manager->organizationAssignments()->delete();
        $this->get("$path/create")->assertNotFound();
        $this->post($path, $credentials)->assertNotFound();
        $manager->update(['role' => PortalRole::ViewOnly]);
        $this->actingAs($manager->fresh(), 'management');
        $this->get("$path/create")->assertForbidden();
        $this->post($path, $credentials)->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_super_admin_can_add_an_administrator_to_a_local_environment(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        Http::fake(['127.0.0.1:8081/*' => Http::response(['status' => 'created'], 201)]);
        $this->get("$path/create")->assertOk()->assertSee('Example / Development');
        $this->post($path, ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'])
            ->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSentCount(1);
    }

    public function test_local_site_hosting_card_and_repair_are_available_to_portal_admins(): void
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
        $this->get("/management/sites/{$site->id}")->assertOk()->assertSee('Hosting details')
            ->assertSee('Managed vanity route: dev.example.vanity.example')->assertSee('Repair site routing');
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/routes/reconcile")
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_customer_confirms_child_deletion_with_site_name_and_is_directed_to_admin_for_managed_routes(): void
    {
        [$site, $user] = $this->organizationSite();
        $child = $this->stage($site);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$child->worker_connection_id, 'worker_connection_id' => $child->worker_connection_id,
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc', 'state' => 'running',
        ]);
        $route = $deployment->routes()->create([
            'site_environment_id' => $child->id, 'kind' => 'site', 'hostname' => 'stage.vanity.example',
            'origin' => 'http://localhost:18083', 'state' => 'configured',
        ]);
        config(['aeris.user_site_provisioning_enabled' => true]);
        Http::fake([
            'worker.example/v1/sites/example-stage' => Http::response(['status' => 'deleted']),
            'worker.example/v1/sites/example/environment-config' => Http::response(['configured' => true, 'environments' => ['development'], 'pending' => []]),
        ]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $sitePath = "/user/organizations/{$site->organization_id}/sites/{$site->id}";
        $deletePath = "$sitePath/environments/{$child->id}";
        $this->get($sitePath)->assertOk()->assertSee('Type example to confirm')
            ->assertDontSee('example-stage')->assertSee('Contact your portal administrator if managed routing needs to be removed.');
        $this->delete($deletePath, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->delete($deletePath, ['confirmation' => $site->slug])->assertSessionHasErrors(['confirmation' => 'Ask your portal administrator to remove managed routing before deleting this environment.']);
        Http::assertNothingSent();
        $route->delete();
        $this->from($deletePath)->delete($deletePath, ['confirmation' => $site->slug])->assertRedirect($sitePath)->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/sites/example-stage') && $request['confirmation'] === 'example-stage');
        $this->assertModelMissing($child);
    }

    public function test_child_deletion_redirects_to_the_site_when_remaining_configuration_cannot_be_updated(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake([
            '*/v1/sites/example-stage' => Http::response(['status' => 'deleted']),
            '*/v1/sites/example/environment-config' => Http::response(['message' => 'Configuration unavailable'], 503),
        ]);
        $path = "/management/sites/{$site->id}";
        $this->from("$path/environments/{$child->id}")
            ->delete("$path/environments/{$child->id}", ['confirmation' => $child->worker_site_slug])
            ->assertRedirect($path)->assertSessionHasErrors('sync_templates');
        $this->assertModelMissing($child);
        $this->get($path)->assertOk();
    }

    public function test_address_change_is_unavailable_without_automatic_cloudflare_routing(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $sitePath = "/user/organizations/{$site->organization_id}/sites/{$site->id}";
        $input = [
            'expected_url' => $environment->url, 'public_url' => 'https://www.user.example',
            'confirmation' => 'www.user.example', 'routing_ready' => '1',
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

    public function test_lost_address_response_retains_the_reservation_and_can_be_confirmed_without_repeating_the_mutation(): void
    {
        [$site] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => ['automatic_domains' => true]]);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$environment->worker_connection_id, 'worker_connection_id' => $environment->worker_connection_id,
            'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'state' => 'running',
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc',
        ]);
        $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'custom.example', 'origin' => 'http://localhost:18082', 'state' => 'configured']);
        Http::fake(['worker.example/v1/sites/example/address' => fn () => throw new ConnectionException('timeout')]);
        $path = "/management/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/address";
        $this->put($path, [
            'expected_url' => $environment->url, 'public_url' => 'https://custom.example',
            'confirmation' => 'custom.example', 'routing_ready' => '1',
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
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'worker_claim_confirmed' => false, 'status' => 'unknown']);
        Http::fakeSequence()->push([$this->workerSite()])->push([
            array_replace($this->workerSite(), ['slug' => 'example-stage']),
        ]);
        $this->post("/management/sites/{$site->id}/environments/{$child->id}/recover",
            ['confirmation' => 'example-stage', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($child);
        $child = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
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
        (new AerisWorker('http://127.0.0.1:8081', str_repeat('w', 32)))->sites();
    }

    public function test_collection_navigation_has_contextual_actions_and_separate_creation_page(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite()])]);
        $this->get('/management/sites')->assertOk()->assertDontSee('Stop containers')->assertDontSee('Update site information')
            ->assertSee('Staging');
        $this->get("/management/sites/{$site->id}")->assertOk()->assertDontSee('<h2>Site record</h2>', false)
            ->assertSee("environments/{$child->id}/information")->assertDontSee("environments/{$child->id}/ssh\"")
            ->assertSee('aria-label="Stop containers: Staging"', false)
            ->assertDontSee('aria-label="SSH settings: Staging"', false)
            ->assertSee('name="action" value="stop"', false)
            ->assertSee('Stopping containers…')->assertSee('Refreshing environment status…')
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

    public function test_portal_sync_automatically_allows_temporary_ssh_and_tracks_one_worker_operation(): void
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
        $this->get("/management/sites/{$site->id}")->assertOk()
            ->assertDontSee('name="temporary_ssh"', false)->assertSee('temporarily enables managed SSH if needed');
        $this->post($path, ['source' => 'development', 'destination' => 'staging'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        $this->assertTrue($run->temporary_ssh);
        Queue::assertPushed(RunSiteEnvironmentSync::class, fn ($job) => $job->runId === $run->id);
        $sync = app(SiteEnvironmentSync::class);
        $this->assertSame('running', $sync->reconcile($run)->state);
        $this->assertSame('succeeded', $sync->reconcile($run->fresh())->state);
        $this->assertTrue($run->fresh()->ssh_restored);
        $this->assertSame(1, $starts);
        $this->assertFalse(str_contains(serialize(new RunSiteEnvironmentSync($run->id)), SiteSshCredential::firstOrFail()->private_key));
    }

    public function test_customer_sync_allows_temporary_ssh_even_if_endpoints_are_initially_enabled(): void
    {
        [$site, $user] = $this->organizationSite();
        $this->stage($site);
        $site->forceFill(['sync_templates' => SiteEnvironmentOperations::defaultTemplates(), 'sync_applied_at' => now()])->saveOrFail();
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/ssh/automation')) {
                return Http::response($this->sshStatus(true) + ['automation_fingerprint' => SiteSshCredential::firstOrFail()->fingerprint]);
            }
            if (str_ends_with($request->url(), '/environment-sync')) {
                $this->assertTrue($request['temporary_ssh']);

                return Http::response(['operation_id' => $request['operation_id'], 'state' => 'succeeded', 'error' => null, 'ssh_restored' => true]);
            }

            return Http::response($this->sshStatus(true));
        });
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get($path)->assertOk()->assertDontSee('name="temporary_ssh"', false);
        $this->post("$path/environments/sync/run", ['source' => 'development', 'destination' => 'staging', 'temporary_ssh' => '0'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        $this->assertTrue($run->temporary_ssh);
        $this->assertSame('succeeded', app(SiteEnvironmentSync::class)->reconcile($run)->state);
        $this->assertTrue($run->fresh()->ssh_restored);
    }

    public function test_production_requires_confirmation_and_unresolved_syncs_block_policy_changes(): void
    {
        $site = $this->site();
        $this->post("/management/sites/{$site->id}/environments/sync/run",
            ['source' => 'staging', 'destination' => 'production'])->assertSessionHasErrors('production_confirmation');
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
        app(SiteEnvironmentSync::class)->disableSsh($site->developmentEnvironment);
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
        $this->postJson("/management/sites/{$site->id}/environments/{$child->id}/lifecycle", ['action' => 'stop'])
            ->assertStatus(409)->assertJsonPath('message', 'Resolve the current synchronization before changing environments. Check its status on the site page.');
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
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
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
            'worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id'),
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
