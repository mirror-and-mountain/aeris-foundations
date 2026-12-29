<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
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
            'aeris.users_enabled' => true,
        ]);
        $this->requireManagementMfa(false);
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
        $this->get('/infrastructure/backups')->assertRedirect();
        $operator = $this->signInManager();
        $this->get('/infrastructure/backups')->assertOk()->assertSee('retained-site')->assertSee('Production')
            ->assertSee('Assigned organization')->assertSee('Site removed')->assertSee('Environment removed')
            ->assertSee('1,234 bytes')->assertSee('other-site')->assertSee('local-site')->assertSee('Packaging')
            ->assertDontSee('role="progressbar"', false)->assertSee('x-ref="confirmDeletion"', false)
            ->assertDontSee('<summary>Delete</summary>', false);

        $operator->update(['role' => PortalRole::OrganizationManager]);
        $operator->organizationAssignments()->create(['organization_id' => $assigned->id]);
        $this->get('/infrastructure/backups')->assertOk()->assertSee('retained-site')
            ->assertDontSee('other-site')->assertDontSee('local-site');

        $operator->update(['role' => PortalRole::ViewOnly]);
        $this->get('/infrastructure/backups')->assertOk()->assertSee('retained-site')->assertSee('other-site')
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
        $this->delete("/backups/{$otherBackup->id}", ['confirmation' => 'delete'])->assertNotFound();
        $this->delete("/backups/{$backup->id}", ['confirmation' => 'incorrect'])->assertSessionHasErrors('confirmation');
        Storage::disk('local')->assertExists('site-backups/'.$backup->id.'.tar.gz');
        $this->delete("/backups/{$backup->id}", ['confirmation' => 'delete'])->assertRedirect('/infrastructure/backups');
        Storage::disk('local')->assertMissing('site-backups/'.$backup->id.'.tar.gz');
        $this->assertDatabaseMissing('site_backups', ['id' => $backup->id]);
        $operator->update(['role' => PortalRole::ViewOnly]);
        $this->delete("/backups/{$otherBackup->id}", ['confirmation' => 'delete'])->assertForbidden();
    }

    public function test_backup_lookup_links_target_live_records_and_survive_source_deletion(): void
    {
        $this->signInManager();
        $organization = Organization::create(['name' => 'Example organization', 'slug' => 'example']);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'example-production', 'status' => 'ready']);
        SiteBackup::create(['organization_id' => $organization->id, 'site_id' => $site->id,
            'site_environment_id' => $environment->id, 'site_slug' => $site->slug,
            'worker_site_slug' => $environment->worker_site_slug, 'environment' => $environment->name, 'state' => 'ready']);
        $siteUrl = route('organizations.sites.show', [$organization->id, $site->id]);
        $organizationUrl = route('organizations.show', $organization);
        $environmentUrl = $siteUrl.'#environment-'.$environment->id;
        $this->get('/infrastructure/backups')->assertOk()->assertSee('href="'.$siteUrl.'"', false)
            ->assertSee('href="'.$environmentUrl.'"', false)->assertSee('href="'.$organizationUrl.'"', false);
        $environment->delete();
        $this->get('/infrastructure/backups')->assertOk()->assertSee('href="'.$siteUrl.'"', false)
            ->assertDontSee('href="'.$environmentUrl.'"', false)->assertSee('Environment removed');
        $site->delete();
        $this->get('/infrastructure/backups')->assertOk()->assertDontSee('href="'.$siteUrl.'"', false)
            ->assertSee('href="'.$organizationUrl.'"', false)->assertSee('Site removed');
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
        $this->get('/infrastructure/backups?q=match&environment=production&state=ready')->assertOk()
            ->assertViewHas('backups', fn ($backups) => $backups->total() === 1)
            ->assertSee('match-site')->assertDontSee('match-staging')->assertDontSee('match-failed')->assertDontSee('match-hidden')
            ->assertSee('class="status status-ready">Complete</span>', false)->assertDontSee('>Ready</span>', false);
        $this->get('/infrastructure/backups?q=Searchable')->assertOk()
            ->assertViewHas('backups', fn ($backups) => $backups->total() === 3);
        $this->get('/infrastructure/backups?environment=invalid')->assertSessionHasErrors('environment');
    }

    public function test_portal_user_directory_filters_by_search_and_role(): void
    {
        $this->signInManager();
        User::create(['name' => 'Alex Manager', 'email' => 'alex@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        User::create(['name' => 'Alex Viewer', 'email' => 'viewer@example.test',
            'password' => 'example-password', 'role' => PortalRole::ViewOnly]);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get('/users?q=Alex&role=organization_manager')
            ->assertOk()->assertSee('alex@example.test')->assertDontSee('viewer@example.test');
    }

    public function test_setup_guide_is_optional_persistent_and_only_available_to_super_admins(): void
    {
        $super = $this->signInManager();
        $this->get('/')->assertOk()->assertDontSee('Welcome to Aeris')->assertDontSee('Start setup');
        $this->get('/setup')->assertOk()->assertSee('No worker has been added yet');
        $this->get('/setup?step=domains')->assertOk()->assertSee('Cloudflare is required to create sites')->assertSee('Configure Cloudflare');
        $this->post('/setup/finish')->assertRedirect('/');
        $this->assertNotNull(PortalSetting::current()->setup_completed_at);
        $this->get('/')->assertDontSee('Welcome to Aeris');
        $this->get('/setup')->assertOk();
        $this->assertDatabaseCount('worker_connections', 0);
        $this->assertDatabaseCount('integrations', 0);
        $super->update(['role' => PortalRole::ViewOnly]);
        $this->get('/setup')->assertForbidden();
        $this->post('/setup/finish')->assertForbidden();
    }

    public function test_setup_introduction_does_not_interrupt_existing_worker_installations(): void
    {
        $this->signInManager();
        WorkerConnection::create(['name' => 'Existing worker', 'url' => 'https://worker.example.test', 'token' => str_repeat('a', 32)]);
        $this->get('/')->assertOk()->assertDontSee('Welcome to Aeris');
        $this->get('/setup')->assertOk()->assertSee('A worker connection is already saved');
    }

    public function test_finishing_setup_preserves_existing_portal_settings(): void
    {
        $this->signInManager();
        PortalSetting::query()->updateOrCreate(['id' => 1], ['portal_name' => 'Custom portal', 'support_email' => 'help@example.test']);
        $this->post('/setup/finish')->assertRedirect('/');
        $setting = PortalSetting::current();
        $this->assertSame('Custom portal', $setting->portal_name);
        $this->assertSame('help@example.test', $setting->support_email);
        $this->assertNotNull($setting->setup_completed_at);
    }

    public function test_super_admin_creates_portal_users_assigns_organizations_and_preserves_a_super_admin(): void
    {
        $super = $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $this->get('/users')->assertRedirect('/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/users')->assertOk()->assertSee('Create a user');
        $this->post('/users', [
            'name' => 'Relationship manager', 'email' => 'RM@example.test', 'role' => 'organization_manager',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password',
        ])->assertRedirect()->assertSessionHas('status');
        $manager = User::where('email', 'rm@example.test')->firstOrFail();
        $this->assertSame(PortalRole::OrganizationManager, $manager->role);
        $this->put("/users/{$super->id}", ['role' => 'view_only'])->assertSessionHasErrors('role');
        $this->post("/users/{$manager->id}/organizations", ['organization_id' => (string) Str::ulid()])->assertNotFound();
        $this->post("/users/{$manager->id}/organizations", ['organization_id' => $organization->id])->assertRedirect();
        $this->post("/users/{$manager->id}/organizations", ['organization_id' => $organization->id])->assertSessionHasErrors('organization_id');
        $this->assertCount(1, $manager->organizationAssignments()->get());
        $this->put("/users/{$manager->id}", ['role' => 'view_only'])->assertRedirect();
        $this->assertSame(PortalRole::ViewOnly, $manager->fresh()->role);
        $this->assertFalse($manager->organizationAssignments()->exists());
    }

    public function test_portal_user_edit_and_deletion_protect_access_and_leave_organizations_intact(): void
    {
        $super = $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $manager = User::create(['name' => 'Manager', 'email' => 'target@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->forceFill(['email_verified_at' => now()])->save();
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/users/{$manager->id}/edit")->assertOk()->assertSee('Assigned organizations');
        $this->get("/users/{$manager->id}/delete")->assertOk()->assertSee('This cannot be undone');
        $this->put("/users/{$manager->id}", ['name' => 'Changed', 'email' => 'NEW@example.test', 'role' => 'organization_manager'])->assertSessionHasNoErrors();
        $this->assertSame('new@example.test', $manager->fresh()->email);
        $this->assertNull($manager->fresh()->email_verified_at);
        $this->put("/users/{$manager->id}", ['email' => strtoupper($super->email), 'role' => 'organization_manager'])->assertSessionHasErrors('email');
        $this->delete("/users/{$manager->id}", ['confirmation' => 'incorrect'])->assertSessionHasErrors('confirmation');
        $this->delete("/users/{$super->id}", ['confirmation' => $super->email])->assertSessionHasErrors('user');
        $this->delete("/users/{$manager->id}", ['confirmation' => 'new@example.test'])->assertRedirect('/users');
        $this->assertDatabaseMissing('users', ['id' => $manager->id]);
        $this->assertDatabaseHas('organizations', ['id' => $organization->id]);
        $this->assertDatabaseMissing('portal_organization_assignments', ['user_id' => $manager->id]);
    }

    public function test_super_admin_cannot_demote_or_delete_their_own_account_even_when_another_exists(): void
    {
        $super = $this->signInManager();
        $other = User::create(['name' => 'Other admin', 'email' => 'other-admin@example.test',
            'password' => 'example-password', 'role' => PortalRole::SuperAdmin]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->put("/users/{$super->id}", ['role' => 'view_only'])->assertSessionHasErrors('role');
        $this->delete("/users/{$super->id}", ['confirmation' => $super->email])->assertSessionHasErrors('user');
        $this->delete("/users/{$other->id}", ['confirmation' => $other->email])->assertRedirect();
        $this->assertSame(PortalRole::SuperAdmin, $super->fresh()->role);
    }

    public function test_organization_manager_is_limited_to_assigned_organizations_and_cannot_access_infrastructure(): void
    {
        $first = Organization::create(['name' => 'Assigned', 'slug' => 'assigned']);
        $second = Organization::create(['name' => 'Other organization', 'slug' => 'other']);
        $firstSite = $first->sites()->create(['application' => 'meros', 'title' => 'Assigned site', 'slug' => 'assigned-site']);
        $domain = $first->domains()->create(['hostname' => 'assigned.test', 'verification_token' => str_repeat('a', 64)]);
        $firstSite->forceFill(['organization_domain_id' => $domain->id])->save();
        $firstSite->environments()->create(['name' => 'development', 'worker_site_slug' => 'assigned-site', 'status' => 'ready', 'worker_action_pending' => 'stop']);
        $secondSite = $second->sites()->create(['application' => 'meros', 'title' => 'Other site', 'slug' => 'other-site']);
        $manager = User::create(['name' => 'Manager', 'email' => 'assigned-manager@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $first->id]);
        $this->actingAs($manager, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/')->assertRedirect('/organizations');
        $this->get('/organizations')->assertOk()->assertSee('Assigned')->assertDontSee('Other organization');
        $this->get('/users')->assertForbidden();
        $this->get("/organizations/{$first->id}/people")->assertNotFound();
        $this->get("/organizations/{$first->id}/workers")->assertForbidden();
        $this->get("/organizations/{$second->id}")->assertNotFound();
        $this->get("/organizations/{$first->id}/sites/{$firstSite->id}")->assertOk()->assertSee('Assigned site')->assertDontSee('Clear operation only');
        $this->get("/organizations/{$first->id}/sites/{$secondSite->id}")->assertNotFound();
        $this->get("/organizations/{$second->id}/sites/{$secondSite->id}")->assertNotFound();
        $this->get("/sites/{$firstSite->id}")->assertNotFound();
        $this->put("/organizations/{$second->id}/details", ['name' => 'Changed', 'slug' => 'changed'])->assertNotFound();
        $this->put("/organizations/{$first->id}/limits", ['site_limit' => 99])->assertNotFound();
        $this->get('/workers')->assertForbidden();
        $this->get('/users')->assertForbidden();
        $this->get('/users/create')->assertForbidden();
        $this->get('/organizations/create')->assertForbidden();
        $this->get('/users/create')->assertForbidden();
        $this->get("/users/{$manager->id}/edit")->assertForbidden();
        $this->delete("/users/{$manager->id}", ['confirmation' => $manager->email])->assertForbidden();
        $this->postJson('/livewire/update', ['components' => []], ['X-Livewire' => 'true'])->assertForbidden();
        $this->put("/organizations/{$first->id}/details", ['name' => 'Updated', 'slug' => 'assigned'])->assertRedirect();
        $this->assertSame('Updated', $first->fresh()->name);
        $manager->organizationAssignments()->delete();
        $this->get("/organizations/{$first->id}")->assertNotFound();
        $this->get("/organizations/{$first->id}/sites/{$firstSite->id}")->assertNotFound();
    }

    public function test_view_only_portal_user_cannot_mutate_or_access_management_livewire(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Read-only site', 'slug' => 'read-only']);
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.test',
            'password' => 'example-password', 'role' => PortalRole::ViewOnly]);
        $this->actingAs($viewer, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/organizations')->assertOk()->assertSee('Example');
        $this->get('/users')->assertForbidden();
        $this->post('/users', [])->assertForbidden();
        $this->get("/organizations/{$organization->id}")->assertOk()->assertSee('Read-only access')->assertDontSee('Delete organization');
        $this->get("/organizations/{$organization->id}/sites/{$site->id}")->assertOk()->assertSee('Read-only site');
        $this->get("/sites/{$site->id}")->assertNotFound();
        $this->post("/organizations/{$organization->id}/existing-members", [
            'user_email' => 'someone@example.test', 'user_role' => 'owner',
        ])->assertNotFound();
        $this->put("/organizations/{$organization->id}/details", ['name' => 'Changed', 'slug' => 'changed'])->assertForbidden();
        $this->delete("/organizations/{$organization->id}", ['confirmation' => 'example'])->assertForbidden();
        $this->post("/organizations/{$organization->id}/invitations", ['email' => 'x@example.test', 'role' => 'owner'])->assertNotFound();
        $this->get('/settings')->assertForbidden();
        $this->postJson('/livewire/update', ['components' => []], ['X-Livewire' => 'true'])->assertForbidden();
        $this->get('/security')->assertOk();
        $this->assertSame('Example', $organization->fresh()->name);
    }

    public function test_role_changes_are_rechecked_and_organization_deletion_clears_assignments(): void
    {
        $super = $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $manager = User::create(['name' => 'Manager', 'email' => 'assigned-manager@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/organizations/{$organization->id}", ['confirmation' => 'example'])->assertRedirect();
        $this->assertFalse($manager->organizationAssignments()->exists());
        $this->actingAs($super, 'web');
        $super->update(['role' => PortalRole::ViewOnly]);
        $this->get('/users')->assertForbidden();
    }
}
