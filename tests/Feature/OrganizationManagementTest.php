<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Livewire\OrganizationManager;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use Symfony\Component\Process\Process;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class OrganizationManagementTest extends TestCase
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
            'aeris.organizations_enabled' => false,
        ]);
        $this->signInManager();
    }

    public function test_feature_defaults_off_and_can_be_enabled_and_disabled_without_deleting_data(): void
    {
        $this->get('/management/settings')->assertOk()->assertDontSee('href="http://localhost/management/organizations"', false);
        $this->get('/management/organizations')->assertNotFound();

        $this->put('/management/settings/features', ['organizations_enabled' => 'enabled'])->assertRedirect('/management/settings/features');
        $this->assertTrue(PortalSetting::current()->organizationsEnabled());
        $this->get('/management/settings')->assertOk()->assertSee('Organizations');
        $this->get('/management/organizations')->assertOk()->assertSee('Create an organization');
        Organization::create(['name' => 'Existing organization', 'slug' => 'existing']);

        $this->put('/management/settings/features', ['organizations_enabled' => 'disabled'])->assertRedirect();
        $this->get('/management/organizations')->assertNotFound();
        $this->assertDatabaseHas('organizations', ['slug' => 'existing']);
        $this->put('/management/settings/features', ['organizations_enabled' => 'enabled'])->assertRedirect();
        $this->get('/management/organizations')->assertOk()->assertSee('Existing organization');
    }

    public function test_management_dashboard_tracks_feature_flags_and_organization_site_scope(): void
    {
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => true]);
        $first = Organization::create(['name' => 'First', 'slug' => 'first']);
        $second = Organization::create(['name' => 'Second', 'slug' => 'second']);
        $first->sites()->create(['title' => 'First site', 'slug' => 'first-site']);
        $second->sites()->create(['title' => 'Other site', 'slug' => 'other-site']);
        Site::create(['title' => 'Local site', 'slug' => 'local-site']);
        User::factory()->create();

        $this->get('/management')->assertOk()->assertSee('Management dashboard')
            ->assertSee('2 organizations')->assertSee('2 organization-owned sites')
            ->assertSee('User accounts: 1')->assertSee('1 users have no organization yet')
            ->assertDontSee('Development sites');
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get("/management/organizations/{$first->id}")->assertOk()
            ->assertSee('First site')->assertDontSee('Other site')->assertDontSee('>Local site</a>', false)
            ->assertSee('<table class="site-table">', false)->assertSee('Search sites');

        config(['aeris.users_enabled' => false]);
        $this->get('/management')->assertOk()->assertDontSee('User accounts:');
    }

    public function test_worker_dashboard_card_respects_management_access_in_both_profiles(): void
    {
        WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        foreach ([false, true] as $enabled) {
            config(['aeris.organizations_enabled' => $enabled]);
            $this->get('/management')->assertOk()->assertSee('Worker connections:')->assertSee('Manage workers')
                ->assertSee(route('workers.index'));
        }
        $this->get('/management/workers')->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/management/workers')->assertOk()
            ->assertSee('Retire a worker')->assertSee('sudo aeris decommission');
        auth('management')->user()->update(['role' => PortalRole::ViewOnly]);
        $this->get('/management')->assertRedirect('/management/organizations');
        $this->get('/management/workers')->assertForbidden();
        auth('management')->logout();
        config(['aeris.users_enabled' => true]);
        $this->actingAs(User::factory()->create(), 'web')->get('/user')->assertOk()->assertDontSee('Manage workers');
    }

    public function test_feature_profiles_set_defaults_without_overriding_explicit_flags(): void
    {
        $script = 'require "vendor/autoload.php"; echo json_encode(require "config/aeris.php");';
        foreach ([
            ['local', false, false, false, false],
            ['hosting', false, false, true, true],
            ['hosting', 'false', 'true', false, true],
        ] as [$profile, $organizations, $users, $expectedOrganizations, $expectedUsers]) {
            $process = new Process([PHP_BINARY, '-r', $script], dirname(__DIR__, 2), [
                'AERIS_FEATURE_PROFILE' => $profile,
                'AERIS_ORGANIZATIONS_ENABLED' => $organizations,
                'AERIS_USERS_ENABLED' => $users,
            ]);
            $process->mustRun();
            $config = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($expectedOrganizations, $config['organizations_enabled']);
            $this->assertSame($expectedUsers, $config['users_enabled']);
        }
        $invalid = new Process([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script], dirname(__DIR__, 2), ['AERIS_FEATURE_PROFILE' => 'invalid']);
        $invalid->run();
        $this->assertFalse($invalid->isSuccessful());
        $this->assertStringContainsString('AERIS_FEATURE_PROFILE must be local or hosting', $invalid->getErrorOutput());
    }

    public function test_user_overview_requires_feature_and_password_confirmation(): void
    {
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => true]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $user = User::factory()->create(['name' => 'Member', 'email' => 'member@example.test']);
        $user->organizations()->attach($organization, ['role' => 'viewer']);
        $this->get('/management/users')->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get('/management/users')->assertOk()->assertSee('Member')->assertSee('member@example.test')
            ->assertSee('Example')->assertSee('Viewer');
        config(['aeris.users_enabled' => false]);
        $this->get('/management/users')->assertNotFound();
        $this->delete("/management/users/{$user->id}", ['confirmation' => $user->email])->assertNotFound();
    }

    public function test_super_admin_can_create_an_independent_user_from_the_directory(): void
    {
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => true]);
        Mail::fake();
        $data = ['name' => 'New user', 'email' => 'USER@example.test',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password'];
        $this->post('/management/users', $data)->assertRedirect('/management/confirm-password');
        $this->assertDatabaseMissing('users', ['email' => 'user@example.test']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/management/users')->assertOk()->assertSee('Create a user');
        $this->post('/management/users', $data)->assertRedirect('/management/users')->assertSessionHas('status');
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('initial-password', $user->password));
        $this->assertNull($user->email_verified_at);
        $this->assertFalse($user->organizations()->exists());
        Mail::assertNothingSent();
        $this->post('/login', ['email' => $user->email, 'password' => 'initial-password'])->assertRedirect('/user');
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_user_creation_rejects_duplicates_and_invalid_passwords(): void
    {
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => true]);
        User::factory()->create(['email' => 'user@example.test']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->from('/management/users')->post('/management/users', [
            'name' => 'Duplicate', 'email' => 'USER@example.test',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password',
        ])->assertSessionHasErrors('email')->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');
        $this->post('/management/users', [
            'name' => 'New user', 'email' => 'new@example.test',
            'password' => str_repeat('a', 73), 'password_confirmation' => str_repeat('a', 73),
        ])->assertSessionHasErrors('password');
        $this->assertDatabaseCount('users', 1);
        config(['aeris.users_enabled' => false]);
        $this->post('/management/users', [])->assertNotFound();
    }

    public function test_management_can_delete_only_confirmed_unattached_user_accounts(): void
    {
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => true]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $member = User::factory()->create(['email' => 'member@example.test']);
        $member->organizations()->attach($organization, ['role' => 'viewer']);
        $orphan = User::factory()->create(['email' => 'orphan@example.test']);
        $orphan->socialAccounts()->create(['provider' => 'github', 'provider_id' => 'orphan-external-id']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/management/users')->assertOk()->assertSee('This account has no organization.')
            ->assertSee('orphan@example.test');
        $this->delete("/management/users/{$member->id}", ['confirmation' => $member->email])->assertSessionHasErrors('user');
        $this->delete("/management/users/{$orphan->id}", ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->assertDatabaseHas('users', ['id' => $orphan->id]);
        $this->delete("/management/users/{$orphan->id}", ['confirmation' => $orphan->email])->assertRedirect('/management/users');
        $this->assertDatabaseMissing('users', ['id' => $orphan->id]);
        $this->assertDatabaseMissing('user_social_accounts', ['user_id' => $orphan->id]);
        $this->assertDatabaseHas('users', ['id' => $member->id]);
    }

    public function test_user_overview_paginates_accounts(): void
    {
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => true]);
        User::factory()->count(51)->create();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/management/users')->assertOk()->assertSee('Page 1 of 2')->assertSee('Next');
        $this->get('/management/users?page=2')->assertOk()->assertSee('Page 2 of 2')->assertSee('Previous');
    }

    public function test_user_and_organization_directories_filter_results(): void
    {
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => true]);
        $first = Organization::create(['name' => 'Acme', 'slug' => 'acme']);
        $second = Organization::create(['name' => 'Bravo', 'slug' => 'bravo']);
        $first->sites()->create(['title' => 'Site', 'slug' => 'test-site']);
        $alice = User::factory()->create(['name' => 'Alice', 'email' => 'alice@example.test']);
        $bob = User::factory()->create(['name' => 'Bob', 'email' => 'bob@example.test']);
        $alice->organizations()->attach($first, ['role' => 'owner']);
        $bob->organizations()->attach($second, ['role' => 'viewer']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/management/users?q=alice&organization={$first->id}")->assertOk()
            ->assertSee('alice@example.test')->assertDontSee('bob@example.test');
        $this->get("/management/users?q=alice&organization={$second->id}")->assertOk()
            ->assertSee('No users found.')->assertDontSee('alice@example.test');
        $this->get("/management/organizations/{$first->id}/people?member_role=viewer")->assertOk()
            ->assertDontSee('alice@example.test');
        $this->get("/management/organizations/{$first->id}/people?member_search=alice&member_role=owner")->assertOk()
            ->assertSee('alice@example.test')->assertDontSee('bob@example.test');
        Livewire::test(OrganizationManager::class)->set('search', 'acme')->assertSee('Acme')->assertDontSee('Bravo');
        Livewire::test(OrganizationManager::class)->set('siteFilter', 'without')->assertSee('Bravo')->assertDontSee('Acme');
    }

    public function test_environment_default_and_portal_overrides_have_clear_precedence(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $this->get('/management/organizations')->assertOk();
        $this->put('/management/settings/features', ['organizations_enabled' => 'disabled'])->assertRedirect();
        $this->get('/management/organizations')->assertNotFound();
        config(['aeris.organizations_enabled' => false]);
        $this->put('/management/settings/features', ['organizations_enabled' => 'enabled'])->assertRedirect();
        $this->get('/management/organizations')->assertOk();
        $this->put('/management/settings/features', ['organizations_enabled' => 'default'])->assertRedirect();
        $this->assertNull(PortalSetting::current()->organizations_enabled);
        $this->get('/management/organizations')->assertNotFound();
        config(['aeris.organizations_enabled' => true]);
        $this->get('/management/organizations')->assertOk();
    }

    public function test_user_feature_override_requires_organizations_and_preserves_accounts(): void
    {
        config(['aeris.users_enabled' => false]);
        $user = User::factory()->create();
        $this->get('/management/settings/features')->assertOk()->assertSee('User sign-in')->assertDontSee('Experimental user sign-in');
        $this->put('/management/settings/features', [
            'organizations_enabled' => 'enabled',
            'users_enabled' => 'enabled',
        ])->assertRedirect();
        $this->get('/login')->assertOk();
        $this->put('/management/settings/features', [
            'organizations_enabled' => 'disabled',
            'users_enabled' => 'enabled',
        ])->assertRedirect();
        $this->get('/login')->assertNotFound();
        $this->assertTrue(PortalSetting::current()->users_enabled);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->put('/management/settings/features', [
            'organizations_enabled' => 'enabled',
            'users_enabled' => 'invalid',
        ])->assertSessionHasErrors('users_enabled');
        $this->get('/login')->assertNotFound();
        $this->put('/management/settings/features', [
            'organizations_enabled' => 'enabled',
            'users_enabled' => 'default',
        ])->assertRedirect();
        $this->assertNull(PortalSetting::current()->users_enabled);
        $this->get('/login')->assertNotFound();
        config(['aeris.users_enabled' => true]);
        $this->get('/login')->assertOk();
    }

    public function test_feature_setting_is_validated_and_preserves_branding(): void
    {
        $this->put('/management/settings/features', ['organizations_enabled' => 'invalid'])->assertSessionHasErrors('organizations_enabled');
        $this->assertDatabaseCount('portal_settings', 0);
        $this->put('/management/settings', ['portal_name' => 'Example', 'palette' => 'plum'])->assertRedirect();
        $this->put('/management/settings/features', ['organizations_enabled' => 'enabled'])->assertRedirect();
        $this->assertDatabaseHas('portal_settings', ['portal_name' => 'Example', 'palette' => 'plum', 'organizations_enabled' => 1]);
        $this->put('/management/settings', ['portal_name' => 'Updated', 'palette' => 'ocean'])->assertRedirect();
        $this->assertTrue(PortalSetting::current()->organizationsEnabled());
    }

    public function test_management_user_can_create_organizations_with_valid_unique_slugs(): void
    {
        config(['aeris.organizations_enabled' => true]);
        Livewire::test(OrganizationManager::class)
            ->set('name', 'Example & Co')
            ->set('slug', 'example-co')
            ->call('create')
            ->assertHasNoErrors()
            ->assertSee('Organization created.')
            ->assertSee('Example &amp; Co', false);
        $this->assertDatabaseHas('organizations', ['name' => 'Example & Co', 'slug' => 'example-co']);

        Livewire::test(OrganizationManager::class)
            ->set('name', 'Duplicate')
            ->set('slug', 'example-co')
            ->call('create')
            ->assertHasErrors(['slug' => 'unique']);
        Livewire::test(OrganizationManager::class)
            ->set('name', '')
            ->set('slug', 'BAD_slug')
            ->call('create')
            ->assertHasErrors(['name' => 'required', 'slug' => 'regex']);
        $this->assertDatabaseCount('organizations', 1);
    }

    public function test_real_livewire_updates_create_only_while_feature_is_enabled(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $page = $this->get('/management/organizations')->assertOk();
        $this->assertMatchesRegularExpression('/wire:snapshot="([^"]+)"/', $page->getContent());
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $payload = ['components' => [[
            'snapshot' => html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5),
            'updates' => ['name' => 'Example', 'slug' => 'example'],
            'calls' => [['path' => '', 'method' => 'create', 'params' => []]],
        ]]];

        $this->withHeader('X-Livewire', 'true')->postJson('/management/livewire/update', $payload)->assertOk();
        $this->assertDatabaseHas('organizations', ['slug' => 'example']);

        $page = $this->get('/management/organizations')->assertOk();
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $payload['components'][0]['snapshot'] = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
        $payload['components'][0]['updates'] = ['name' => 'Another', 'slug' => 'another'];
        $this->put('/management/settings/features', ['organizations_enabled' => 'disabled'])->assertRedirect();
        $this->withHeader('X-Livewire', 'true')->postJson('/management/livewire/update', $payload)->assertNotFound();
        $this->assertDatabaseCount('organizations', 1);
    }

    public function test_feature_controls_require_management_authentication_and_mfa(): void
    {
        auth('management')->logout();
        $this->put('/management/settings/features', ['organizations_enabled' => 'enabled'])->assertRedirect('/management/login');
        $this->get('/management/organizations')->assertRedirect('/management/login');
        $this->assertFalse(PortalSetting::current()->organizationsEnabled());

        $this->actingAs(PortalUser::firstOrFail(), 'management');
        config(['aeris.management_require_mfa' => true]);
        $this->put('/management/settings/features', ['organizations_enabled' => 'enabled'])->assertRedirect('/management/security');
        $this->assertFalse(PortalSetting::current()->organizationsEnabled());
    }

    public function test_manager_can_edit_and_delete_organization_without_user_feature(): void
    {
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => false]);
        $organization = Organization::create(['name' => 'Original', 'slug' => 'original']);
        $this->get("/management/organizations/{$organization->id}")->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/management/organizations/{$organization->id}/settings")->assertOk()->assertSee('Organization details')->assertDontSee('Invite a user');
        $this->put("/management/organizations/{$organization->id}/details", ['name' => 'Renamed', 'slug' => 'renamed'])->assertRedirect();
        $this->assertDatabaseHas('organizations', ['id' => $organization->id, 'name' => 'Renamed', 'slug' => 'renamed']);
        $this->delete("/management/organizations/{$organization->id}", ['confirmation' => 'original'])->assertSessionHasErrors('confirmation');
        $this->delete("/management/organizations/{$organization->id}", ['confirmation' => 'renamed'])->assertRedirect('/management/organizations');
        $this->assertDatabaseMissing('organizations', ['id' => $organization->id]);
    }

    public function test_organization_deletion_preserves_dependencies_and_user_accounts(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $site = $organization->sites()->create(['title' => 'Site', 'slug' => 'site']);
        $domain = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/management/organizations/{$organization->id}";
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasErrors('organization');
        $site->delete();
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasErrors('organization');
        $domain->delete();
        $this->delete($path, ['confirmation' => 'example', 'delete_last_accounts' => 1])->assertSessionHasErrors('delete_last_accounts');
        $this->delete($path, ['confirmation' => 'example'])->assertRedirect('/management/organizations');
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('organization_user', ['organization_id' => $organization->id]);
    }

    public function test_manager_can_set_and_clear_domain_limit_without_removing_existing_domains(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/management/organizations/{$organization->id}/limits";
        $this->put($path, ['domain_limit' => -1])->assertSessionHasErrors('domain_limit');
        $this->put($path, ['domain_limit' => 0])->assertRedirect();
        $this->assertSame(0, $organization->fresh()->domain_limit);
        $this->assertSame(1, $organization->domains()->count());
        $this->put($path, ['domain_limit' => ''])->assertRedirect();
        $this->assertNull($organization->fresh()->domain_limit);
    }

    public function test_manager_can_change_site_limit_without_removing_sites(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $organization->sites()->create(['title' => 'Existing', 'slug' => 'existing']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/management/organizations/{$organization->id}/limits";
        $this->put($path, ['domain_limit' => '', 'site_limit' => -1])->assertSessionHasErrors('site_limit');
        $this->put($path, ['domain_limit' => '', 'site_limit' => 0])->assertRedirect();
        $this->assertSame(0, $organization->fresh()->site_limit);
        $this->put($path, ['domain_limit' => 2])->assertRedirect();
        $this->assertSame(0, $organization->fresh()->site_limit);
        $this->put($path, ['domain_limit' => 2, 'site_limit' => ''])->assertRedirect();
        $this->assertNull($organization->fresh()->site_limit);
        $this->assertSame(1, $organization->sites()->count());
    }

    public function test_manager_can_remove_a_domain_claim_only_after_external_resources_are_resolved(): void
    {
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => false]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $domain = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $resource = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'creating',
        ]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}";
        $this->delete($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->delete($path, ['confirmation' => 'example.com'])->assertSessionHasErrors('domain');
        $resource->delete();
        $this->delete($path, ['confirmation' => 'example.com'])->assertRedirect();
        $this->assertDatabaseMissing('organization_domains', ['id' => $domain->id]);
    }

    public function test_worker_assignments_can_be_shared_but_guard_deletion_and_url_changes(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $first = Organization::create(['name' => 'First', 'slug' => 'first']);
        $second = Organization::create(['name' => 'Second', 'slug' => 'second']);
        $worker = WorkerConnection::create(['name' => 'Shared worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32), 'server_label' => 'Shared VM']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/management/organizations/{$first->id}/workers")->assertOk()
            ->assertSee('<table class="site-table">', false)->assertSee('No workers assigned.');
        $this->post("/management/organizations/{$first->id}/workers", ['worker_connection_id' => $worker->id])->assertRedirect();
        $this->post("/management/organizations/{$first->id}/workers", ['worker_connection_id' => $worker->id])->assertSessionHasErrors('worker_connection_id');
        $this->post("/management/organizations/{$second->id}/workers", ['worker_connection_id' => $worker->id])->assertRedirect();
        $this->get("/management/organizations/{$first->id}/workers")->assertOk()
            ->assertSee('<table class="site-table">', false)->assertSee(route('workers.show', $worker))
            ->assertSee('Shared worker')->assertSee('Shared VM')
            ->assertSee(route('organizations.workers.destroy', [$first, $worker->id]))->assertSee('Remove worker assignment')
            ->assertSee('$refs.removeWorker.showModal()', false)
            ->assertDontSee('No workers assigned.');
        $this->delete("/management/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $this->put("/management/workers/{$worker->id}", [
            'name' => 'Shared worker', 'url' => 'https://other.example', 'password' => str_repeat('b', 32),
        ])->assertSessionHasErrors('url');
        $this->delete("/management/organizations/{$first->id}", ['confirmation' => 'first'])->assertSessionHasErrors('organization');
        $this->delete("/management/organizations/{$first->id}/workers/{$worker->id}")->assertSessionHasErrors('confirmation');
        $this->assertDatabaseHas('organization_worker_assignments', ['organization_id' => $first->id, 'worker_connection_id' => $worker->id]);
        $this->delete("/management/organizations/{$first->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
        $this->delete("/management/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $this->delete("/management/organizations/{$second->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
        $this->delete("/management/workers/{$worker->id}")->assertRedirect('/management/workers');
    }

    public function test_worker_assignment_removal_form_submits_confirmation(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $markup = $this->get("/management/organizations/{$organization->id}/workers")->assertOk()->getContent();
        $document = new \DOMDocument;
        $this->assertTrue($document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);
        $action = route('organizations.workers.destroy', [$organization, $worker->id]);
        $forms = $xpath->query('//form[@action="'.$action.'"]');
        $this->assertCount(1, $forms);
        $inputs = $xpath->query('.//input[@type="hidden" and @name and not(@disabled)]', $forms->item(0));
        $payload = [];
        foreach ($inputs as $input) {
            $payload[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        $this->assertSame('DELETE', $payload['_method'] ?? null);
        $this->assertSame('1', $payload['confirmation'] ?? null);
        $this->post($action, $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('organization_worker_assignments', ['organization_id' => $organization->id, 'worker_connection_id' => $worker->id]);
    }

    public function test_assignment_cannot_be_removed_while_an_organization_environment_uses_the_worker(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $organization->sites()->create(['title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'site', 'worker_connection_id' => $worker->id,
            'status' => 'provisioning', 'worker_claim_confirmed' => false]);
        $this->withSession(['auth.password_confirmed_at' => time()])->get("/management/organizations/{$organization->id}/workers")->assertOk()
            ->assertSee('Sites or unfinished site operations still use this worker.')
            ->assertSee('disabled aria-label="Remove worker assignment"', false)
            ->assertDontSee(route('organizations.workers.destroy', [$organization, $worker->id]));
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/management/organizations/{$organization->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasErrors('worker_connection_id');
        $environment->update(['status' => 'ready', 'worker_claim_confirmed' => true, 'worker_deletion_pending' => true]);
        $this->delete("/management/organizations/{$organization->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasErrors('worker_connection_id');
        $this->delete("/management/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $this->assertDatabaseHas('organization_worker_assignments', ['organization_id' => $organization->id, 'worker_connection_id' => $worker->id]);
    }

    public function test_worker_assignment_is_blocked_by_organization_recovery_source_and_destination_only(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $source = WorkerConnection::create(['name' => 'Source', 'url' => 'https://source.example', 'token' => str_repeat('a', 32)]);
        $destination = WorkerConnection::create(['name' => 'Destination', 'url' => 'https://destination.example', 'token' => str_repeat('b', 32)]);
        foreach ([$source, $destination] as $worker) {
            $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
            $other->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        }
        $site = $organization->sites()->create(['title' => 'Site', 'slug' => 'site']);
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'migration', 'state' => 'unknown',
            'destination_worker_id' => $destination->id, 'environments' => [['worker_id' => $source->id]], 'routing' => []]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach ([$source, $destination] as $worker) {
            $this->delete("/management/organizations/{$organization->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasErrors('worker_connection_id');
            $this->delete("/management/organizations/{$other->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
        }
        $this->get("/management/organizations/{$organization->id}/workers")->assertSee('Sites or unfinished site operations still use this worker.');
        $recovery->update(['state' => 'ready']);
        $this->delete("/management/organizations/{$organization->id}/workers/{$source->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
    }

    public function test_worker_assignment_removal_is_scoped_to_its_organization(): void
    {
        config(['aeris.organizations_enabled' => true]);
        $first = Organization::create(['name' => 'First', 'slug' => 'first']);
        $second = Organization::create(['name' => 'Second', 'slug' => 'second']);
        $worker = WorkerConnection::create(['id' => 999, 'name' => 'Assigned worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $first->workerAssignments()->create(['worker_connection_id' => $worker->id]);

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/management/organizations/{$second->id}/workers", ['worker_connection_id' => 999999])->assertNotFound();
        $this->delete("/management/organizations/{$second->id}/workers/{$worker->id}")->assertNotFound();
        $this->get("/management/organizations/{$first->id}/workers")->assertOk()->assertSee('Assigned worker');
        $this->delete("/management/organizations/{$first->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('organization_worker_assignments', ['organization_id' => $first->id, 'worker_connection_id' => $worker->id]);
    }
}
