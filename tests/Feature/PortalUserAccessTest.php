<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Mail\OrganizationInvitationMail;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\User;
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

    public function test_assigned_operator_can_claim_domains_using_management_access_even_when_also_signed_in_as_a_user(): void
    {
        Http::fake();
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
        $this->get("/management/organizations/{$first->id}")->assertOk()->assertSee('assigned@example.test')->assertDontSee('Assign a saved worker');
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
