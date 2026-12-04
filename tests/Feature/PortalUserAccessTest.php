<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Mail\OrganizationInvitationMail;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\Integration;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteSshCredential;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CloudflareRouting;
use MM\Aeris\Services\SiteSshKeys;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class PortalUserAccessTest extends TestCase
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
            'aeris.management_require_mfa' => false,
        ]);
    }

    public function test_backup_inventory_retains_source_details_and_scopes_portal_access(): void
    {
        $assigned = Organization::create(['name' => 'Assigned organization', 'slug' => 'assigned']);
        $other = Organization::create(['name' => 'Other organization', 'slug' => 'other']);
        foreach ([
            [$assigned->id, 'retained-site', 'production'],
            [$other->id, 'other-site', 'staging'],
            [null, 'local-site', 'development'],
        ] as [$organizationId, $slug, $environment]) {
            SiteBackup::create([
                'organization_id' => $organizationId, 'site_slug' => $slug, 'worker_site_slug' => $slug,
                'environment' => $environment, 'state' => 'ready', 'size' => 1234,
            ]);
        }
        SiteBackup::create(['organization_id' => $assigned->id, 'site_slug' => 'running-site',
            'worker_site_slug' => 'running-site', 'environment' => 'production', 'state' => 'running', 'phase' => 'packaging']);
        $this->get('/management/backups')->assertRedirect();
        $operator = $this->signInManager();
        $this->get('/management/backups')->assertOk()->assertSee('retained-site')->assertSee('Production')
            ->assertSee('Assigned organization')->assertSee('Site removed')->assertSee('Environment removed')
            ->assertSee('1,234 bytes')->assertSee('other-site')->assertSee('local-site')->assertSee('Packaging')
            ->assertDontSee('role="progressbar"', false)->assertSee('x-ref="confirmDeletion"', false)
            ->assertDontSee('<summary>Delete</summary>', false);

        $operator->update(['role' => PortalRole::OrganizationManager]);
        $operator->organizationAssignments()->create(['organization_id' => $assigned->id]);
        $this->get('/management/backups')->assertOk()->assertSee('retained-site')
            ->assertDontSee('other-site')->assertDontSee('local-site');

        $operator->update(['role' => PortalRole::ViewOnly]);
        $this->get('/management/backups')->assertOk()->assertSee('retained-site')->assertSee('other-site')
            ->assertDontSee('local-site')->assertDontSee('x-ref="confirmDeletion"', false);
    }

    public function test_backup_deletion_requires_management_access_and_confirmation(): void
    {
        Storage::fake('local');
        $assigned = Organization::create(['name' => 'Assigned', 'slug' => 'assigned']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $backup = SiteBackup::create(['organization_id' => $assigned->id, 'site_slug' => 'old-site',
            'worker_site_slug' => 'old-site', 'environment' => 'production', 'state' => 'ready']);
        $otherBackup = SiteBackup::create(['organization_id' => $other->id, 'site_slug' => 'other-site',
            'worker_site_slug' => 'other-site', 'environment' => 'staging', 'state' => 'ready']);
        Storage::disk('local')->put('site-backups/'.$backup->id.'.tar.gz', 'private');
        $operator = $this->signInManager();
        $operator->update(['role' => PortalRole::OrganizationManager]);
        $operator->organizationAssignments()->create(['organization_id' => $assigned->id]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete("/management/backups/{$otherBackup->id}", ['confirmation' => 'delete'])->assertNotFound();
        $this->delete("/management/backups/{$backup->id}", ['confirmation' => 'incorrect'])->assertSessionHasErrors('confirmation');
        Storage::disk('local')->assertExists('site-backups/'.$backup->id.'.tar.gz');
        $this->delete("/management/backups/{$backup->id}", ['confirmation' => 'delete'])->assertRedirect('/management/backups');
        Storage::disk('local')->assertMissing('site-backups/'.$backup->id.'.tar.gz');
        $this->assertDatabaseMissing('site_backups', ['id' => $backup->id]);
        $operator->update(['role' => PortalRole::ViewOnly]);
        $this->delete("/management/backups/{$otherBackup->id}", ['confirmation' => 'delete'])->assertForbidden();
    }

    public function test_backup_lookup_links_target_live_records_and_survive_source_deletion(): void
    {
        $this->signInManager();
        $organization = Organization::create(['name' => 'Example organization', 'slug' => 'example']);
        $site = $organization->sites()->create(['title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'example-production', 'status' => 'ready']);
        SiteBackup::create(['organization_id' => $organization->id, 'site_id' => $site->id,
            'site_environment_id' => $environment->id, 'site_slug' => $site->slug,
            'worker_site_slug' => $environment->worker_site_slug, 'environment' => $environment->name, 'state' => 'ready']);
        $siteUrl = route('organizations.sites.show', [$organization->id, $site->id]);
        $organizationUrl = route('organizations.show', $organization);
        $environmentUrl = $siteUrl.'#environment-'.$environment->id;
        $this->get('/management/backups')->assertOk()->assertSee('href="'.$siteUrl.'"', false)
            ->assertSee('href="'.$environmentUrl.'"', false)->assertSee('href="'.$organizationUrl.'"', false);
        $environment->delete();
        $this->get('/management/backups')->assertOk()->assertSee('href="'.$siteUrl.'"', false)
            ->assertDontSee('href="'.$environmentUrl.'"', false)->assertSee('Environment removed');
        $site->delete();
        $this->get('/management/backups')->assertOk()->assertDontSee('href="'.$siteUrl.'"', false)
            ->assertSee('href="'.$organizationUrl.'"', false)->assertSee('Site removed');
        PortalSetting::create(['id' => 1, 'portal_name' => 'Aeris', 'palette' => 'forest', 'organizations_enabled' => false]);
        $this->get('/management/backups')->assertOk()->assertDontSee('href="'.$organizationUrl.'"', false)
            ->assertSee('Example organization');
    }

    public function test_global_backup_search_and_filters_stay_within_assigned_organizations(): void
    {
        $organization = Organization::create(['name' => 'Searchable organization', 'slug' => 'searchable']);
        $other = Organization::create(['name' => 'Other organization', 'slug' => 'other']);
        foreach ([
            [$organization->id, 'match-site', 'production', 'ready'],
            [$organization->id, 'match-staging', 'staging', 'ready'],
            [$organization->id, 'match-failed', 'production', 'failed'],
            [$other->id, 'match-hidden', 'production', 'ready'],
        ] as [$organizationId, $slug, $environment, $state]) {
            SiteBackup::create(['organization_id' => $organizationId, 'site_slug' => $slug,
                'worker_site_slug' => $slug, 'environment' => $environment, 'state' => $state]);
        }
        $manager = $this->signInManager();
        $manager->update(['role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->get('/management/backups?q=match&environment=production&state=ready')->assertOk()
            ->assertViewHas('backups', fn ($backups) => $backups->total() === 1)
            ->assertSee('match-site')->assertDontSee('match-staging')->assertDontSee('match-failed')->assertDontSee('match-hidden')
            ->assertSee('class="status status-ready">Complete</span>', false)->assertDontSee('>Ready</span>', false);
        $this->get('/management/backups?q=Searchable')->assertOk()
            ->assertViewHas('backups', fn ($backups) => $backups->total() === 3);
        $this->get('/management/backups?environment=invalid')->assertSessionHasErrors('environment');
    }

    public function test_portal_user_directory_filters_by_search_and_role(): void
    {
        $this->signInManager();
        PortalUser::create(['name' => 'Alex Manager', 'email' => 'alex@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        PortalUser::create(['name' => 'Alex Viewer', 'email' => 'viewer@example.test',
            'password' => 'example-password', 'role' => PortalRole::ViewOnly]);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get('/management/portal-users?q=Alex&role=organization_manager')
            ->assertOk()->assertSee('alex@example.test')->assertDontSee('viewer@example.test');
    }

    public function test_setup_guide_is_optional_persistent_and_only_available_to_super_admins(): void
    {
        $super = $this->signInManager();
        $this->get('/management')->assertOk()->assertSee('Welcome to your portal')->assertSee('Start setup');
        $this->get('/management/setup')->assertOk()->assertSee('No worker has been added yet');
        $this->get('/management/setup?step=domains')->assertOk()->assertSee('Cloudflare is optional')->assertSee('Configure Cloudflare');
        $this->post('/management/setup/finish')->assertRedirect('/management');
        $this->assertNotNull(PortalSetting::current()->setup_completed_at);
        $this->get('/management')->assertDontSee('Welcome to your portal');
        $this->get('/management/setup')->assertOk();
        $this->assertDatabaseCount('worker_connections', 0);
        $this->assertDatabaseCount('integrations', 0);
        $super->update(['role' => PortalRole::ViewOnly]);
        $this->get('/management/setup')->assertForbidden();
        $this->post('/management/setup/finish')->assertForbidden();
    }

    public function test_setup_introduction_does_not_interrupt_existing_worker_installations(): void
    {
        $this->signInManager();
        WorkerConnection::create(['name' => 'Existing worker', 'url' => 'https://worker.example.test', 'token' => str_repeat('a', 32)]);
        $this->get('/management')->assertOk()->assertDontSee('Welcome to your portal');
        $this->get('/management/setup')->assertOk()->assertSee('A worker connection is already saved');
    }

    public function test_finishing_setup_preserves_existing_portal_settings(): void
    {
        $this->signInManager();
        PortalSetting::create(['id' => 1, 'portal_name' => 'Custom portal', 'palette' => 'ocean', 'organizations_enabled' => false]);
        $this->post('/management/setup/finish')->assertRedirect('/management');
        $setting = PortalSetting::current();
        $this->assertSame('Custom portal', $setting->portal_name);
        $this->assertSame('ocean', $setting->palette);
        $this->assertFalse($setting->organizations_enabled);
        $this->assertNotNull($setting->setup_completed_at);
    }

    public function test_assigned_operator_can_claim_domains_using_management_access_even_when_also_signed_in_as_a_user(): void
    {
        Http::fake();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'connected-test-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32), 'domains_enabled' => true]]);
        $organization = Organization::create(['name' => 'Assigned', 'slug' => 'assigned']);
        $other = Organization::create(['name' => 'Unassigned', 'slug' => 'unassigned']);
        $manager = $this->signInManager();
        $manager->update(['role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->actingAs(User::factory()->create(), 'web')->withSession(['auth.password_confirmed_at' => time()]);

        $this->get("/management/organizations/{$organization->id}/domains")->assertOk()
            ->assertSee('action="'.route('organizations.domains.store', $organization).'"', false)
            ->assertDontSee('action="'.route('user.organizations.domains.store', $organization).'"', false);
        $this->post("/management/organizations/{$organization->id}/domains", ['hostname' => 'assigned.example'])
            ->assertRedirect(route('organizations.domains', $organization))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('organization_domains', ['organization_id' => $organization->id, 'hostname' => 'assigned.example']);
        $this->get("/management/organizations/{$other->id}/domains")->assertNotFound();
        $this->post("/management/organizations/{$other->id}/domains", ['hostname' => 'other.example'])->assertNotFound();
        $this->assertDatabaseCount('organization_domains', 1);
        Http::assertNothingSent();
    }

    public function test_super_admin_creates_portal_users_assigns_organizations_and_preserves_a_super_admin(): void
    {
        $super = $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $this->get('/management/portal-users')->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/management/portal-users')->assertOk()->assertSee('Create a portal user');
        $this->post('/management/portal-users', [
            'name' => 'Relationship manager', 'email' => 'RM@example.test', 'role' => 'organization_manager',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password',
        ])->assertRedirect()->assertSessionHas('status');
        $manager = PortalUser::where('email', 'rm@example.test')->firstOrFail();
        $this->assertSame(PortalRole::OrganizationManager, $manager->role);
        $this->put("/management/portal-users/{$super->id}", ['role' => 'view_only'])->assertSessionHasErrors('role');
        $this->post("/management/portal-users/{$manager->id}/organizations", ['organization_id' => 99999])->assertNotFound();
        $this->post("/management/portal-users/{$manager->id}/organizations", ['organization_id' => $organization->id])->assertRedirect();
        $this->post("/management/portal-users/{$manager->id}/organizations", ['organization_id' => $organization->id])->assertSessionHasErrors('organization_id');
        $this->assertCount(1, $manager->organizationAssignments()->get());
        $this->put("/management/portal-users/{$manager->id}", ['role' => 'view_only'])->assertRedirect();
        $this->assertSame(PortalRole::ViewOnly, $manager->fresh()->role);
        $this->assertFalse($manager->organizationAssignments()->exists());
    }

    public function test_portal_user_edit_and_deletion_protect_access_and_leave_organizations_intact(): void
    {
        $super = $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $manager = PortalUser::create(['name' => 'Manager', 'email' => 'target@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->forceFill(['email_verified_at' => now()])->save();
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/management/portal-users/{$manager->id}/edit")->assertOk()->assertSee('Assigned organizations');
        $this->get("/management/portal-users/{$manager->id}/delete")->assertOk()->assertSee('This cannot be undone');
        $this->put("/management/portal-users/{$manager->id}", ['name' => 'Changed', 'email' => 'NEW@example.test', 'role' => 'organization_manager'])->assertSessionHasNoErrors();
        $this->assertSame('new@example.test', $manager->fresh()->email);
        $this->assertNull($manager->fresh()->email_verified_at);
        $this->put("/management/portal-users/{$manager->id}", ['email' => strtoupper($super->email), 'role' => 'organization_manager'])->assertSessionHasErrors('email');
        $this->delete("/management/portal-users/{$manager->id}", ['confirmation' => 'incorrect'])->assertSessionHasErrors('confirmation');
        $this->delete("/management/portal-users/{$super->id}", ['confirmation' => $super->email])->assertSessionHasErrors('user');
        $this->delete("/management/portal-users/{$manager->id}", ['confirmation' => 'new@example.test'])->assertRedirect('/management/portal-users');
        $this->assertDatabaseMissing('portal_users', ['id' => $manager->id]);
        $this->assertDatabaseHas('organizations', ['id' => $organization->id]);
        $this->assertDatabaseMissing('portal_organization_assignments', ['portal_user_id' => $manager->id]);
    }

    public function test_super_admin_cannot_demote_or_delete_their_own_account_even_when_another_exists(): void
    {
        $super = $this->signInManager();
        $other = PortalUser::create(['name' => 'Other admin', 'email' => 'other-admin@example.test',
            'password' => 'example-password', 'role' => PortalRole::SuperAdmin]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->put("/management/portal-users/{$super->id}", ['role' => 'view_only'])->assertSessionHasErrors('role');
        $this->delete("/management/portal-users/{$super->id}", ['confirmation' => $super->email])->assertSessionHasErrors('user');
        $this->delete("/management/portal-users/{$other->id}", ['confirmation' => $other->email])->assertRedirect();
        $this->assertSame(PortalRole::SuperAdmin, $super->fresh()->role);
    }

    public function test_organization_manager_is_limited_to_assigned_organizations_and_cannot_access_infrastructure(): void
    {
        $first = Organization::create(['name' => 'Assigned', 'slug' => 'assigned']);
        $second = Organization::create(['name' => 'Other organization', 'slug' => 'other']);
        $firstSite = $first->sites()->create(['title' => 'Assigned site', 'slug' => 'assigned-site']);
        $domain = $first->domains()->create(['hostname' => 'assigned.test', 'verification_token' => str_repeat('a', 64)]);
        $firstSite->forceFill(['organization_domain_id' => $domain->id])->save();
        $firstSite->environments()->create(['name' => 'development', 'worker_site_slug' => 'assigned-site', 'status' => 'ready', 'worker_action_pending' => 'stop']);
        $secondSite = $second->sites()->create(['title' => 'Other site', 'slug' => 'other-site']);
        $assignedUser = User::factory()->create(['email' => 'assigned@example.test']);
        $otherUser = User::factory()->create(['email' => 'other@example.test']);
        $assignedUser->organizations()->attach($first, ['role' => 'owner']);
        $otherUser->organizations()->attach($second, ['role' => 'owner']);
        $manager = PortalUser::create(['name' => 'Manager', 'email' => 'assigned-manager@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $first->id]);
        $this->actingAs($manager, 'management')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/management')->assertRedirect('/management/organizations');
        $this->get('/management/organizations')->assertOk()->assertSee('Assigned')->assertDontSee('Other organization');
        $this->get('/management/users')->assertOk()->assertSee('assigned@example.test')->assertDontSee('other@example.test');
        $this->get('/management/users')->assertDontSee('Create a user');
        $this->post('/management/users', [])->assertForbidden();
        $this->get("/management/organizations/{$first->id}/people")->assertOk()->assertSee('assigned@example.test')->assertDontSee('Assign a saved worker');
        $this->get("/management/organizations/{$first->id}/workers")->assertForbidden();
        $this->get("/management/organizations/{$first->id}/domain-tools")->assertNotFound();
        $this->get("/management/organizations/{$first->id}")->assertDontSee('Add an existing user');
        $this->post("/management/organizations/{$first->id}/existing-members", [
            'user_email' => $otherUser->email, 'user_role' => 'owner',
        ])->assertForbidden();
        $this->get("/management/organizations/{$second->id}")->assertNotFound();
        $this->get("/management/organizations/{$first->id}/sites/{$firstSite->id}")->assertOk()->assertSee('Assigned site')->assertDontSee('Clear operation only');
        $this->get("/management/organizations/{$first->id}/sites/{$secondSite->id}")->assertNotFound();
        $this->get("/management/organizations/{$second->id}/sites/{$secondSite->id}")->assertNotFound();
        $this->get("/management/sites/{$firstSite->id}")->assertForbidden();
        $this->put("/management/organizations/{$second->id}/details", ['name' => 'Changed', 'slug' => 'changed'])->assertNotFound();
        $this->put("/management/organizations/{$first->id}/limits", ['site_limit' => 99])->assertForbidden();
        $this->get('/management/workers')->assertForbidden();
        $this->get('/management/portal-users')->assertForbidden();
        $this->get('/management/portal-users/create')->assertForbidden();
        $this->get('/management/organizations/create')->assertForbidden();
        $this->get('/management/users/create')->assertForbidden();
        $this->get("/management/portal-users/{$manager->id}/edit")->assertForbidden();
        $this->delete("/management/portal-users/{$manager->id}", ['confirmation' => $manager->email])->assertForbidden();
        $this->postJson('/management/livewire/update', ['components' => []], ['X-Livewire' => 'true'])->assertForbidden();
        $this->put("/management/organizations/{$first->id}/details", ['name' => 'Updated', 'slug' => 'assigned'])->assertRedirect();
        $this->assertSame('Updated', $first->fresh()->name);
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $this->post("/management/organizations/{$first->id}/invitations", ['email' => 'new@example.test', 'role' => 'member'])->assertRedirect();
        Mail::assertSent(OrganizationInvitationMail::class);
        $manager->organizationAssignments()->delete();
        $this->get("/management/organizations/{$first->id}")->assertNotFound();
        $this->get("/management/organizations/{$first->id}/sites/{$firstSite->id}")->assertNotFound();
    }

    public function test_hosting_controls_are_visible_and_available_only_to_authorized_portal_users(): void
    {
        $super = $this->signInManager();
        $organization = Organization::create(['name' => 'Customer', 'slug' => 'customer']);
        $owner = User::factory()->create();
        $owner->organizations()->attach($organization, ['role' => 'owner']);
        $worker = WorkerConnection::create(['name' => 'Private hosting worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $site = $organization->sites()->create(['title' => 'Public site', 'slug' => 'public-site']);
        $environment = $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'private-worker-id', 'worker_connection_id' => $worker->id,
            'worker_claim_confirmed' => true, 'status' => 'ready', 'port' => 18082, 'url' => 'https://site.example.test',
        ]);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32), 'state' => 'running',
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc',
        ]);
        $route = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'site.example.test', 'origin' => 'http://localhost:18082', 'state' => 'configured',
        ]);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('reconcile')->twice()->withArgs(fn ($argument) => $argument->id === $route->id);
        $routing->shouldReceive('remove')->once()->withArgs(fn ($argument, $confirmation) => $argument->id === $route->id && $confirmation === $route->hostname);
        $this->app->instance(CloudflareRouting::class, $routing);
        $keys = Mockery::mock(SiteSshKeys::class);
        $keys->shouldReceive('ensure')->twice()
            ->withArgs(fn ($argument, $enable, $rotate) => $argument->id === $environment->id && ! $enable && $rotate)
            ->andReturn(new SiteSshCredential);
        $this->app->instance(SiteSshKeys::class, $keys);
        Http::fake(['worker.example/*/ssh' => Http::response([
            'enabled' => false, 'port' => 0, 'username' => '', 'path' => '', 'host_key' => '', 'fingerprints' => [],
        ])]);
        config(['aeris.user_site_provisioning_enabled' => true]);
        $this->withSession(['auth.password_confirmed_at' => time(), 'user.password_confirmed_at' => time()]);
        $management = "/management/organizations/{$organization->id}/sites/{$site->id}";
        $customer = "/user/organizations/{$organization->id}/sites/{$site->id}";
        $managementRoutes = "$management/environments/{$environment->id}/routes";
        $customerRoutes = "$customer/environments/{$environment->id}/routes";
        $managementSsh = "$management/environments/{$environment->id}/ssh";
        $customerSsh = "$customer/environments/{$environment->id}/ssh";

        $this->get($management)->assertOk()->assertSee('Hosting details')->assertSee('Private hosting worker')
            ->assertSee('private-worker-id')->assertDontSee('Managed vanity route: site.example.test')
            ->assertDontSee('Repair site routing')->assertDontSee('Remove vanity route')->assertDontSee('Reconcile owned routing')
            ->assertSee('Rotate automation key')->assertDontSee('SSH settings');
        $this->post("$managementSsh/rotate")->assertRedirect()->assertSessionHasNoErrors();
        $this->post("$managementRoutes/reconcile")->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($owner, 'web');
        $this->get($customer)->assertOk()->assertDontSee('Hosting details')->assertDontSee('Private hosting worker')
            ->assertDontSee('private-worker-id')->assertDontSee('Worker ID')->assertDontSee('Worker port')
            ->assertDontSee('Managed vanity route:')->assertDontSee('Repair site routing')->assertDontSee('Remove vanity route')
            ->assertDontSee('Rotate automation key')->assertDontSee('SSH settings')->assertDontSee('name="public_keys"', false);
        $this->get($customerSsh)->assertNotFound();
        $this->put($customerSsh)->assertNotFound();
        $this->delete($customerSsh)->assertNotFound();
        $this->post("$customerSsh/rotate")->assertNotFound();
        $this->post("$customerRoutes/reconcile")->assertForbidden();
        $this->delete($customerRoutes, ['confirmation' => $route->hostname])->assertForbidden();
        $this->assertModelExists($route);

        $manager = PortalUser::create(['name' => 'Assigned manager', 'email' => 'assigned@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->actingAs($manager, 'management');
        $this->get($management)->assertOk()->assertSee('Hosting details')->assertDontSee('Repair site routing')->assertSee('Rotate automation key');
        $otherSite = $organization->sites()->create(['title' => 'Other', 'slug' => 'other']);
        $otherEnvironment = $otherSite->environments()->create(['name' => 'development', 'worker_site_slug' => 'other', 'status' => 'ready']);
        $this->post("$management/environments/{$otherEnvironment->id}/ssh/rotate")->assertNotFound();
        $this->post("$managementSsh/rotate")->assertRedirect()->assertSessionHasNoErrors();
        $this->post("$managementRoutes/reconcile")->assertRedirect()->assertSessionHasNoErrors();
        $this->delete($managementRoutes, ['confirmation' => $route->hostname])->assertRedirect()->assertSessionHasNoErrors();
        $manager->organizationAssignments()->delete();
        $this->get($management)->assertNotFound();
        $this->post("$managementRoutes/reconcile")->assertNotFound();
        $this->post("$managementSsh/rotate")->assertNotFound();
        $this->delete($managementRoutes, ['confirmation' => $route->hostname])->assertNotFound();

        $super->update(['role' => PortalRole::ViewOnly]);
        $this->actingAs($super->fresh(), 'management');
        $this->get($management)->assertOk()->assertSee('Hosting details')->assertDontSee('Managed vanity route: site.example.test')
            ->assertDontSee('Repair site routing')->assertDontSee('Remove vanity route')->assertDontSee('Rotate automation key');
        $this->post("$managementRoutes/reconcile")->assertForbidden();
        $this->post("$managementSsh/rotate")->assertForbidden();
        $this->delete($managementRoutes, ['confirmation' => $route->hostname])->assertForbidden();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.cloudflare.com'));
    }

    public function test_view_only_portal_user_cannot_mutate_or_access_management_livewire(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $site = $organization->sites()->create(['title' => 'Read-only site', 'slug' => 'read-only']);
        $viewer = PortalUser::create(['name' => 'Viewer', 'email' => 'viewer@example.test',
            'password' => 'example-password', 'role' => PortalRole::ViewOnly]);
        $this->actingAs($viewer, 'management')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/management/organizations')->assertOk()->assertSee('Example');
        $this->get('/management/users')->assertOk()->assertDontSee('Create a user');
        $this->post('/management/users', [])->assertForbidden();
        $this->get("/management/organizations/{$organization->id}")->assertOk()->assertSee('Read-only access')->assertDontSee('Delete organization');
        $this->get("/management/organizations/{$organization->id}/sites/{$site->id}")->assertOk()->assertSee('Read-only site');
        $this->get("/management/sites/{$site->id}")->assertForbidden();
        $this->post("/management/organizations/{$organization->id}/existing-members", [
            'user_email' => 'someone@example.test', 'user_role' => 'owner',
        ])->assertForbidden();
        $this->put("/management/organizations/{$organization->id}/details", ['name' => 'Changed', 'slug' => 'changed'])->assertForbidden();
        $this->delete("/management/organizations/{$organization->id}", ['confirmation' => 'example'])->assertForbidden();
        $this->post("/management/organizations/{$organization->id}/invitations", ['email' => 'x@example.test', 'role' => 'owner'])->assertForbidden();
        $this->get('/management/settings')->assertForbidden();
        $this->postJson('/management/livewire/update', ['components' => []], ['X-Livewire' => 'true'])->assertForbidden();
        $this->get('/management/security')->assertOk();
        $this->assertSame('Example', $organization->fresh()->name);
    }

    public function test_role_changes_are_rechecked_and_organization_deletion_clears_assignments(): void
    {
        $super = $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $manager = PortalUser::create(['name' => 'Manager', 'email' => 'assigned-manager@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/management/organizations/{$organization->id}", ['confirmation' => 'example'])->assertRedirect();
        $this->assertFalse($manager->organizationAssignments()->exists());
        $this->actingAs($super, 'management');
        $super->update(['role' => PortalRole::ViewOnly]);
        $this->get('/management/portal-users')->assertForbidden();
    }
}
