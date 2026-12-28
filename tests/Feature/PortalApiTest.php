<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Models\WebhookEndpoint;
use MM\Aeris\Api\Models\WebhookEvent;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentSync;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class PortalApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Configure isolated local requests without changing any running portal data.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->requireManagementMfa(false);
        Http::preventStrayRequests();
    }

    public function test_tokens_are_hashed_shown_once_and_have_editable_labels(): void
    {
        $operator = $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $response = $this->postJson('/settings/api', ['label' => 'Automation', 'permissions' => ['sites' => 'write']])
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $secret = $response->json('secret');
        $token = ApiToken::query()->sole();
        $this->assertSame(hash('sha256', $secret), $token->getRawOriginal('token_hash'));
        $this->assertStringNotContainsString($secret, json_encode($token->getAttributes()));
        $this->assertArrayNotHasKey('token_hash', $token->toArray());
        $this->assertArrayNotHasKey('user_id', $token->getAttributes());
        $this->get('/settings/api')->assertOk()->assertSee('Automation')->assertDontSee($secret);
        $this->assertStringNotContainsString($secret, json_encode(session()->all()));
        $this->patch("/settings/api/{$token->id}", ['label' => 'Renamed', 'abilities' => ['users:write']])->assertRedirect();
        $this->assertSame('Renamed', $token->fresh()->label);
        $this->assertSame(['sites:write'], $token->fresh()->abilities);
        $this->assertSame(hash('sha256', $secret), $token->fresh()->getRawOriginal('token_hash'));
        $this->get("/settings/api/{$token->id}")->assertMethodNotAllowed();
    }

    public function test_rotation_and_revocation_invalidate_old_credentials_without_a_browser_session(): void
    {
        $issued = ApiToken::issue('Rotation', ['sites:read']);
        $this->withToken($issued['secret'])->getJson('/api/v1/sites')->assertOk();
        $operator = $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $replacement = $this->postJson("/settings/api/{$issued['token']->id}/rotate", ['confirmation' => 1])
            ->assertOk()->json('secret');
        $this->assertNotSame($issued['secret'], $replacement);
        Auth::forgetGuards();
        $this->withToken($issued['secret'])->getJson('/api/v1/sites')->assertUnauthorized();
        $this->withToken($replacement)->getJson('/api/v1/sites')->assertOk();
        $this->assertNotNull($issued['token']->fresh()->last_used_at);
        $this->actingAs($operator, 'web');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete("/settings/api/{$issued['token']->id}", ['confirmation' => 1])->assertRedirect();
        $this->withToken($replacement)->getJson('/api/v1/sites')->assertUnauthorized();
    }

    public function test_org_managers_can_manage_only_their_organisations_tokens(): void
    {
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $operator = $this->signInManager();
        $operator->update(['role' => PortalRole::OrganizationManager]);
        $operator->organizationAssignments()->create(['organization_id' => $organization->id]);
        $portal = ApiToken::issue('Portal secret', ['users:write'])['token'];
        $foreign = ApiToken::issue('Other secret', ['sites:read'], $other->id)['token'];
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/settings/api')->assertForbidden();
        $this->get("/organizations/{$organization->id}/api")->assertOk()->assertDontSee('Portal secret')->assertDontSee('Other secret');
        $this->get("/organizations/{$other->id}/api")->assertNotFound();
        $this->postJson("/organizations/{$organization->id}/api", ['label' => 'Org key', 'permissions' => ['sites' => 'write', 'users' => 'write']])
            ->assertUnprocessable();
        $this->postJson("/organizations/{$organization->id}/api", ['label' => 'Org key', 'permissions' => ['sites' => 'write', 'workers' => 'read']])
            ->assertCreated();
        $this->assertDatabaseHas('api_tokens', ['label' => 'Org key', 'organization_id' => $organization->id]);
        foreach ([$portal, $foreign] as $token) {
            $this->patch("/organizations/{$organization->id}/api/{$token->id}", ['label' => 'Stolen'])->assertNotFound();
            $this->postJson("/organizations/{$organization->id}/api/{$token->id}/rotate", ['confirmation' => 1])->assertNotFound();
            $this->delete("/organizations/{$organization->id}/api/{$token->id}", ['confirmation' => 1])->assertNotFound();
        }
        $operator->update(['role' => PortalRole::ViewOnly]);
        $this->get("/organizations/{$organization->id}/api")->assertForbidden();
    }

    /**
     * Demo permissions are granted only to portal-wide API tokens.
     *
     * @return void
     */
    public function test_demo_permission_is_available_only_to_portal_tokens(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/settings/api')->assertOk()->assertSee('Demo sites')->assertSee('name="permissions[demos]"', false);
        $this->postJson('/settings/api', ['label' => 'Demo', 'permissions' => ['demos' => 'write']])->assertCreated();
        $token = ApiToken::where('label', 'Demo')->firstOrFail();
        $this->assertSame(['demos:write'], $token->abilities);
        $this->assertTrue($token->allows('demos:read'));
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $this->postJson("/organizations/{$organization->id}/api", ['label' => 'Invalid', 'permissions' => ['demos' => 'write']])
            ->assertUnprocessable();
        $this->get("/organizations/{$organization->id}/api")->assertOk()->assertDontSee('name="permissions[demos]"', false);
    }

    public function test_browser_authentication_cannot_replace_bearer_authentication(): void
    {
        $this->signInManager();
        $this->getJson('/api/v1/sites')->assertUnauthorized();
        $this->withToken('invalid')->getJson('/api/v1/sites')->assertUnauthorized();
        $token = ApiToken::issue('Workers only', ['workers:read']);
        $this->withToken($token['secret'])->getJson('/api/v1/users')->assertForbidden();
        $this->getJson('/api/v1/sites')->assertForbidden();
        $this->postJson('/api/v1/sites', [])->assertForbidden();
        $this->getJson('/api/v1/workers')->assertOk();
        $this->getJson('/api/v1/workers/not-an-id')->assertNotFound();
        $this->getJson('/api/v1/workers/99999999999999999999')->assertNotFound();
    }

    public function test_organization_credentials_filter_all_inventories_and_nested_identifiers(): void
    {
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $assigned = $this->worker('Assigned');
        $foreign = $this->worker('Foreign');
        $organization->workerAssignments()->create(['worker_connection_id' => $assigned->id]);
        $owned = $organization->sites()->create(['application' => 'meros', 'slug' => 'owned-site', 'title' => 'Owned site']);
        $hidden = $other->sites()->create(['application' => 'meros', 'slug' => 'hidden-site', 'title' => 'Hidden site']);
        $ownedEnvironment = $owned->environments()->create(['name' => 'development', 'status' => 'stopped']);
        $hiddenEnvironment = $hidden->environments()->create(['name' => 'development', 'status' => 'stopped']);
        $issued = ApiToken::issue('Org read', ['sites:read', 'workers:read', 'organizations:read'], $organization->id);
        $this->withToken($issued['secret']);
        $this->getJson('/api/v1/sites')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $owned->id);
        $this->getJson('/api/v1/workers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $assigned->id)->assertDontSee('private-worker-secret');
        $this->getJson('/api/v1/organizations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $organization->id);
        $this->getJson("/api/v1/sites/{$hidden->id}")->assertNotFound();
        $this->getJson("/api/v1/organizations/{$other->id}")->assertNotFound();
        $this->getJson("/api/v1/workers/{$foreign->id}")->assertNotFound();
        $this->getJson("/api/v1/workers/{$foreign->id}/capacity")->assertNotFound();
        $this->getJson("/api/v1/sites/{$owned->id}/environments/{$hiddenEnvironment->id}")->assertNotFound();
        $this->getJson("/api/v1/sites/{$owned->id}/environments/{$ownedEnvironment->id}")->assertOk();
        $organization->workerAssignments()->delete();
        $this->getJson('/api/v1/workers')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_organization_write_cannot_expand_worker_or_portal_authority(): void
    {
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $worker = $this->worker('Unassigned');
        $issued = ApiToken::issue('Org write', ['organizations:write', 'sites:write'], $organization->id);
        $this->withToken($issued['secret']);
        $this->postJson('/api/v1/organizations', ['name' => 'New', 'slug' => 'new'])->assertForbidden();
        $this->putJson("/api/v1/organizations/{$organization->id}", ['name' => 'Renamed', 'slug' => 'owned'])->assertOk();
        $this->putJson("/api/v1/organizations/{$other->id}", ['name' => 'Stolen', 'slug' => 'stolen'])->assertNotFound();
        $this->postJson("/api/v1/organizations/{$organization->id}/workers", ['worker_connection_id' => $worker->id])->assertForbidden();
        $this->deleteJson("/api/v1/organizations/{$organization->id}/workers/{$worker->id}", ['confirmation' => 1])->assertForbidden();
        $this->putJson("/api/v1/organizations/{$organization->id}/limits", ['site_limit' => 100])->assertNotFound();
        $this->postJson('/api/v1/sites', ['organization_id' => $other->id])->assertNotFound();
        $this->getJson('/api/v1/users')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_portal_organization_write_reuses_worker_assignments_and_deletion_guards(): void
    {
        $worker = $this->worker('Registered');
        $this->withToken(ApiToken::issue('Organizations', ['organizations:write'])['secret']);
        $id = $this->postJson('/api/v1/organizations', ['name' => 'Created', 'slug' => 'created'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/organizations/{$id}/limits", ['domain_limit' => 1, 'site_limit' => 1])->assertNotFound();
        $this->postJson("/api/v1/organizations/{$id}/workers", ['worker_connection_id' => $worker->id])->assertOk();
        $this->getJson("/api/v1/organizations/{$id}")->assertOk()->assertJsonPath('data.worker_ids.0', $worker->id)
            ->assertJsonMissingPath('data.site_limit')->assertJsonMissingPath('data.domain_limit');
        $this->deleteJson("/api/v1/organizations/{$id}", ['confirmation' => 'created'])->assertUnprocessable();
        $this->deleteJson("/api/v1/organizations/{$id}/workers/{$worker->id}", ['confirmation' => 1])->assertOk();
        $this->deleteJson("/api/v1/organizations/{$id}", ['confirmation' => 'created'])->assertOk();
    }

    /**
     * Inspect worker sizes before assignment without expanding organization token access.
     *
     * @return void
     */
    public function test_worker_size_inspection_reports_capacity_and_assignment_without_reserving(): void
    {
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $rootWorker = $this->worker('Root');
        $candidate = $this->worker('Candidate');
        $organization->workerAssignments()->create(['worker_connection_id' => $rootWorker->id]);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'status' => 'ready', 'worker_connection_id' => $rootWorker->id]);
        $capacity = $this->workerCapacity();
        $capacity['size_presets'] = 'recommended';
        $capacity['environments_registered'] = 2;
        $capacity['remaining'] = ['cpu_millis' => 1100, 'memory_mb' => 1792];
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $this->withToken(ApiToken::issue('Operator', ['workers:read', 'sites:read', 'organizations:write'])['secret']);
        $url = "/api/v1/workers/{$candidate->id}/sizes?environment=production&site_id={$site->id}";
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('worker_assigned', false)->assertJsonPath('placement_supported', false)
            ->assertJsonPath('capacity.environments_registered', 2)
            ->assertJsonPath('sizes.0.name', 'Basic')->assertJsonPath('sizes.0.available', true)
            ->assertJsonPath('sizes.1.name', 'Standard')->assertJsonPath('sizes.1.available', false);
        $this->postJson("/api/v1/organizations/{$organization->id}/workers", ['worker_connection_id' => $candidate->id])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('worker_assigned', true)->assertJsonPath('placement_supported', false);
        $this->getJson($url.'&disk_mb=1')->assertUnprocessable();
        $sizes = EnvironmentSizes::defaults();
        $sizes['production'][0]['disk_mb'] = 1;
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->environment_sizes = $sizes;
        $settings->saveOrFail();
        $this->getJson($url)->assertOk()->assertJsonPath('sizes.0.available', false)
            ->assertJsonStructure(['sizes' => [['errors' => ['resource_disk_mb']]]]);
        $this->getJson("/api/v1/workers/{$rootWorker->id}/sizes?environment=staging&site_id={$site->id}")
            ->assertOk()->assertJsonPath('placement_supported', true);
        $this->withToken(ApiToken::issue('Org read', ['workers:read', 'sites:read'], $organization->id)['secret']);
        $organization->workerAssignments()->where('worker_connection_id', $candidate->id)->delete();
        $this->getJson($url)->assertNotFound();
        $this->withToken(ApiToken::issue('Workers only', ['workers:read'])['secret']);
        $this->getJson($url)->assertForbidden();
    }

    /**
     * Respect funded ceilings and distinguish an existing slot from a new site.
     *
     * @return void
     */
    public function test_worker_size_inspection_preserves_existing_guarantees_and_site_slots(): void
    {
        $worker = $this->worker('Worker');
        $organization = Organization::create(['name' => 'Funded', 'slug' => 'funded']);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'funded', 'title' => 'Funded',
            'resource_plan' => ResourcePlans::profiles()['lightweight']]);
        $site->environments()->create(['name' => 'development', 'status' => 'ready', 'worker_connection_id' => $worker->id]);
        $capacity = $this->workerCapacity();
        $capacity['remaining'] = ['cpu_millis' => 0, 'memory_mb' => 0];
        $capacity['reserved'] = $capacity['budget'];
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $this->withToken(ApiToken::issue('Operator', ['workers:read', 'sites:read'])['secret']);
        $url = "/api/v1/workers/{$worker->id}/sizes?environment=staging";
        $this->getJson($url.'&site_id='.$site->id)->assertOk()
            ->assertJsonPath('sizes.0.available', false)->assertJsonPath('sizes.1.available', false);
        $this->getJson($url)->assertOk()->assertJsonPath('sizes.0.available', false);
    }

    /**
     * Inspect remote group capability and distinguish existing groups from new site slots.
     *
     * @return void
     */
    public function test_worker_size_inspection_accounts_for_remote_groups(): void
    {
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $root = $this->worker('Root');
        $candidate = $this->worker('Candidate');
        $root->update(['url' => 'https://root.example.test']);
        $candidate->update(['url' => 'https://candidate.example.test']);
        $organization->workerAssignments()->create(['worker_connection_id' => $root->id]);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'status' => 'ready', 'worker_connection_id' => $root->id]);
        $capacity = $this->workerCapacity();
        $groupSupported = true;
        $sourceSupported = true;
        Http::fake(function ($request) use ($capacity, &$groupSupported, &$sourceSupported) {
            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity,
                'distributed_sync_supported' => true,
                'theme_seed_supported' => ! str_contains($request->url(), 'root.example') || $sourceSupported,
                'theme_seed_group_supported' => $groupSupported]);
        });
        $this->withToken(ApiToken::issue('Operator', ['workers:read', 'sites:read'])['secret']);
        $url = "/api/v1/workers/{$candidate->id}/sizes?environment=production&site_id={$site->id}";
        $this->getJson($url)->assertOk()->assertJsonPath('worker_assigned', false)
            ->assertJsonPath('placement_supported', true)->assertJsonPath('sizes.0.available', true);
        $sourceSupported = false;
        $this->getJson($url)->assertOk()->assertJsonPath('placement_supported', false);
        $sourceSupported = true;
        $site->environments()->create(['name' => 'staging', 'status' => 'ready', 'worker_connection_id' => $candidate->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('placement_supported', true)->assertJsonPath('sizes.0.available', true);
        $groupSupported = false;
        $this->getJson($url)->assertOk()->assertJsonPath('placement_supported', false);
    }

    /**
     * Do not fabricate sizes when a worker has not opted into any.
     *
     * @return void
     */
    public function test_worker_size_inspection_uses_portal_defaults_without_worker_advertising(): void
    {
        $worker = $this->worker('Worker');
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $this->workerCapacity()])]);
        $this->withToken(ApiToken::issue('Operator', ['workers:read'])['secret']);
        $this->getJson("/api/v1/workers/{$worker->id}/sizes?environment=production")
            ->assertOk()->assertJsonCount(3, 'sizes');
        $this->getJson("/api/v1/workers/{$worker->id}/capacity")->assertOk()
            ->assertJsonStructure(['capacity'])->assertJsonMissingPath('profiles')->assertJsonMissingPath('suggested_plan');
        $this->getJson("/api/v1/workers/{$worker->id}/sizes?environment=invalid")->assertUnprocessable();
    }

    /**
     * Expose portal-defined sizes without requiring a worker or leaking other permissions.
     *
     * @return void
     */
    public function test_size_catalog_is_available_to_site_tokens(): void
    {
        $sizes = EnvironmentSizes::defaults();
        $sizes['staging'][0] = ['id' => 'custom', 'name' => 'Custom', 'cpu_millis' => 1000, 'memory_mb' => 2048, 'disk_mb' => 500];
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->environment_sizes = $sizes;
        $settings->saveOrFail();

        $this->getJson('/api/v1/sizes')->assertUnauthorized();
        $this->withToken(ApiToken::issue('Workers', ['workers:read'])['secret']);
        $this->getJson('/api/v1/sizes')->assertForbidden();
        $this->withToken(ApiToken::issue('Site writer', ['sites:write'])['secret']);
        $this->getJson('/api/v1/sizes')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.staging.0.id', 'custom')->assertJsonPath('data.staging.0.disk_mb', 500);
        $this->getJson('/api/v1/sizes?environment=staging')->assertOk()
            ->assertJsonPath('data.0.id', 'custom')->assertJsonPath('data.0.cpu_millis', 1000);
        $this->getJson('/api/v1/sizes?environment=invalid')->assertUnprocessable();
        Http::assertNothingSent();
    }

    /**
     * Expose confirmed clone and synchronization operations within the site boundary.
     *
     * @return void
     */
    public function test_site_sync_and_clone_api_preserve_confirmation_and_ownership(): void
    {
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'owned-site', 'title' => 'Owned']);
        $foreign = $other->sites()->create(['application' => 'meros', 'slug' => 'foreign-site', 'title' => 'Foreign']);
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'production',
            'state' => 'queued', 'phase' => 'safety_backup', 'selection' => ['theme' => true]]);
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'clone', 'state' => 'queued', 'phase' => 'preparing',
            'environments' => [], 'routing' => []]);
        $sync = $this->mock(SiteEnvironmentSync::class);
        $sync->shouldReceive('queue')->once()->andReturn($run);
        $sync->shouldReceive('reconcile')->once()->withArgs(fn (SiteSyncRun $candidate, bool $inspectOnly) => $candidate->id === $run->id && $inspectOnly)->andReturn($run);
        $this->mock(SiteRecoveries::class)->shouldReceive('clone')->once()->andReturn($recovery);
        $this->withToken(ApiToken::issue('Owned', ['sites:write'], $organization->id)['secret']);
        $selection = ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []];
        $input = ['source' => 'development', 'destination' => 'production', 'selection' => $selection, 'overwrite_confirmation' => true];
        $this->postJson("/api/v1/sites/{$site->id}/synchronizations", $input)->assertUnprocessable()->assertJsonValidationErrors('production_confirmation');
        $this->postJson("/api/v1/sites/{$site->id}/synchronizations", $input + ['production_confirmation' => 'production'])
            ->assertAccepted()->assertJsonPath('data.id', $run->id);
        $this->getJson("/api/v1/sites/{$site->id}/synchronizations/{$run->id}")->assertOk()->assertJsonPath('data.state', 'queued');
        $this->postJson("/api/v1/sites/{$site->id}/synchronizations/{$run->id}/reconcile")->assertOk()->assertJsonPath('data.id', $run->id);
        $this->postJson("/api/v1/sites/{$site->id}/clone", ['source' => 'production', 'destination' => 'staging'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->postJson("/api/v1/sites/{$site->id}/clone", ['source' => 'production', 'destination' => 'staging', 'confirmation' => 'overwrite'])
            ->assertAccepted()->assertJsonPath('data.id', $recovery->id);
        $this->getJson("/api/v1/sites/{$site->id}/recoveries/{$recovery->id}")->assertOk()->assertJsonPath('data.kind', 'clone');
        $this->getJson("/api/v1/sites/{$foreign->id}/synchronizations/{$run->id}")->assertNotFound();
        $this->getJson("/api/v1/sites/{$foreign->id}/recoveries/{$recovery->id}")->assertNotFound();
    }

    /**
     * Surface queue failures and prevent read-only tokens from starting mutations.
     *
     * @return void
     */
    public function test_site_sync_api_surfaces_queue_errors_and_requires_write_permission(): void
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $this->mock(SiteEnvironmentSync::class)->shouldReceive('queue')->once()
            ->andThrow(new \RuntimeException('Worker is unavailable.'));
        $input = ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => true,
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []]];
        $this->withToken(ApiToken::issue('Read only', ['sites:read'])['secret']);
        $this->postJson("/api/v1/sites/{$site->id}/synchronizations", $input)->assertForbidden();
        $this->withToken(ApiToken::issue('Writer', ['sites:write'])['secret']);
        $this->postJson("/api/v1/sites/{$site->id}/synchronizations", $input)
            ->assertStatus(409)->assertJsonPath('errors.sync.0', 'Worker is unavailable.');
    }

    public function test_portal_user_write_reuses_password_rules_role_changes_and_last_admin_protection(): void
    {
        $admin = User::create(['name' => 'Last admin', 'email' => 'admin@example.test', 'password' => 'safe-password-example', 'role' => 'super_admin']);
        $this->withToken(ApiToken::issue('User automation', ['users:write'])['secret']);
        $this->putJson("/api/v1/users/{$admin->id}", ['role' => 'view_only'])->assertUnprocessable();
        $this->deleteJson("/api/v1/users/{$admin->id}", ['confirmation' => $admin->email])->assertUnprocessable();
        $password = 'Very-strong-test-password-345!';
        $id = $this->postJson('/api/v1/users', ['name' => 'Created', 'email' => 'CREATED@example.test',
            'role' => 'organization_manager', 'password' => $password, 'password_confirmation' => $password])
            ->assertCreated()->assertDontSee($password)->assertJsonMissingPath('data.password')->json('data.id');
        $this->getJson('/api/v1/users')->assertOk()->assertJsonCount(2, 'data')->assertDontSee('remember_token')->assertDontSee('two_factor');
        $this->putJson("/api/v1/users/{$id}", ['name' => 'Updated', 'role' => 'view_only'])->assertOk()->assertJsonPath('data.name', 'Updated');
        $this->deleteJson("/api/v1/users/{$id}", ['confirmation' => 'created@example.test'])->assertOk();
    }

    public function test_worker_mutation_routes_do_not_exist_even_for_full_portal_tokens(): void
    {
        $worker = $this->worker('Read only');
        $this->withToken(ApiToken::issue('Full portal', ApiToken::supportedAbilities(false))['secret']);
        $this->postJson('/api/v1/workers', [])->assertMethodNotAllowed();
        $this->putJson("/api/v1/workers/{$worker->id}", [])->assertMethodNotAllowed();
        $this->deleteJson("/api/v1/workers/{$worker->id}")->assertMethodNotAllowed();
    }

    /**
     * Provision portal-wide API sites with explicit monitoring or the unchanged opt-out default.
     *
     * @param  bool  $enabled  Whether the request opts into monitoring.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_site_provisioning_accepts_down_detection(bool $enabled): void
    {
        Queue::fake();
        $worker = $this->worker('Local');
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->fakeCloudflareSiteRouting();
        $catalog = EnvironmentSizes::defaults();
        $catalog['development'][0] = ['id' => 'custom', 'name' => 'Custom', 'cpu_millis' => 1400, 'memory_mb' => 2200, 'disk_mb' => 0];
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->environment_sizes = $catalog;
        $settings->saveOrFail();
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => array_replace($this->workerCapacity(), ['size_presets' => 'recommended'])]);
            }

            return Http::response(['application' => 'meros', 'slug' => $request['slug'], 'title' => $request['title'],
                'environment' => 'development', 'port' => 45678, 'url' => $request['public_url'],
                'status' => 'provisioning', 'error' => null, 'resources' => $request['resources']], 202);
        });
        $this->withToken(ApiToken::issue('Provisioner', ['sites:write'])['secret']);
        $input = ['title' => 'Local', 'slug' => 'local', 'worker_connection_id' => $worker->id, 'organization_id' => $organization->id,
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'size_id' => 'custom',
            'password' => 'safe-site-password', 'password_confirmation' => 'safe-site-password'];
        $this->postJson('/api/v1/sites', $input + ['uptime_enabled' => 'invalid'])->assertUnprocessable();
        Http::assertNothingSent();
        if ($enabled) {
            $input['uptime_enabled'] = true;
        }
        $siteId = $this->postJson('/api/v1/sites', $input)->assertAccepted()
            ->assertJsonPath('data.environments.0.size_snapshot.name', 'Custom')
            ->assertJsonPath('data.environments.0.size_snapshot.id', 'custom')
            ->assertJsonPath('data.environments.0.uptime_enabled', $enabled)
            ->assertJsonPath('data.environments.0.uptime_state', $enabled ? 'pending' : 'disabled')
            ->json('data.id');
        $environment = Site::findOrFail($siteId)->rootEnvironment;
        $this->assertSame(['cpu_millis' => 1400, 'memory_mb' => 2200, 'disk_mb' => 0],
            ResourcePlans::total([$environment->resource_allocation]));
        $enabled ? $this->assertNotNull($environment->uptime_token) : $this->assertNull($environment->uptime_token);
    }

    /**
     * Fence updates, enforce site-write scope and avoid exposing monitoring tokens.
     *
     * @return void
     */
    public function test_api_down_detection_updates_are_scoped_validated_and_idempotent(): void
    {
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'owned', 'title' => 'Owned']);
        $environment = $site->environments()->create(['name' => 'production', 'status' => 'ready',
            'worker_claim_confirmed' => true, 'status_revision' => 5]);
        $other = Site::create(['application' => 'meros', 'slug' => 'other', 'title' => 'Other']);
        $foreign = $other->environments()->create(['name' => 'production', 'status' => 'ready', 'worker_claim_confirmed' => true]);
        $path = "/api/v1/sites/{$site->id}/environments/{$environment->id}/uptime";
        $this->withToken(ApiToken::issue('Reader', ['sites:read'], $organization->id)['secret']);
        $this->putJson($path, ['enabled' => true])->assertForbidden();
        $this->withToken(ApiToken::issue('Writer', ['sites:write'], $organization->id)['secret']);
        $this->putJson("/api/v1/sites/{$other->id}/environments/{$foreign->id}/uptime", ['enabled' => true])->assertNotFound();
        $this->putJson("/api/v1/sites/{$site->id}/environments/{$foreign->id}/uptime", ['enabled' => true])->assertNotFound();
        $this->putJson($path, [])->assertUnprocessable();
        $this->putJson($path, ['enabled' => 'invalid'])->assertUnprocessable();
        foreach ([
            ['worker_claim_confirmed' => false],
            ['worker_claim_confirmed' => true, 'worker_deletion_pending' => true],
            ['worker_deletion_pending' => false, 'worker_action_pending' => 'start'],
        ] as $pending) {
            $environment->update($pending);
            $this->putJson($path, ['enabled' => true])->assertConflict();
        }
        $environment->update(['worker_action_pending' => null]);
        $this->putJson($path, ['enabled' => true])->assertOk()
            ->assertJsonPath('data.uptime_enabled', true)->assertJsonPath('data.uptime_state', 'pending')
            ->assertJsonPath('data.status_revision', 6)->assertJsonMissingPath('data.uptime_token')
            ->assertJsonMissingPath('data.uptime_status');
        $token = $environment->fresh()->uptime_token;
        $this->assertNotNull($token);
        $this->getJson("/api/v1/sites/{$site->id}")->assertOk()
            ->assertJsonPath('data.environments.0.uptime_enabled', true)->assertDontSee($token);
        $this->putJson($path, ['enabled' => true])->assertOk()->assertJsonPath('data.status_revision', 6);
        $this->assertSame($token, $environment->fresh()->uptime_token);
        $this->putJson($path, ['enabled' => false])->assertOk()
            ->assertJsonPath('data.uptime_enabled', false)->assertJsonPath('data.uptime_state', 'disabled');
        $this->assertNotSame($token, $environment->fresh()->uptime_token);
        Http::assertNothingSent();
    }

    public function test_site_write_provisions_owned_sites_funded_environments_and_lifecycle_then_deletes_them(): void
    {
        Queue::fake();
        $organization = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $worker = $this->worker('Assigned');
        (new WebhookEndpoint(['organization_id' => $organization->id, 'label' => 'Client',
            'url' => 'https://1.1.1.1/webhooks', 'events' => WebhookEndpoint::EVENTS]))
            ->forceFill(['signing_secret' => 'test-only-signing-secret'])->save();
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->fakeCloudflareSiteRouting();
        $remote = [];
        Http::preventStrayRequests();
        $capacityAvailable = true;
        Http::fake(function ($request) use (&$remote, &$capacityAvailable) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v1/worker') {
                $capacity = $this->workerCapacity();
                if (! $capacityAvailable) {
                    $capacity['remaining'] = ['cpu_millis' => 0, 'memory_mb' => 0];
                }

                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity]);
            }
            if ($path === '/v1/sites' && $request->method() === 'POST') {
                $input = $request->data();
                $port = 45678 + count($remote);
                $remote[$input['slug']] = [
                    'application' => 'meros', 'slug' => $input['slug'], 'title' => $input['title'], 'environment' => $input['environment'],
                    'port' => $port, 'url' => $input['public_url'] ?? 'http://localhost:'.$port, 'status' => 'ready', 'error' => null,
                    'resources' => $input['resources'],
                    'reserve_all_environments' => $input['reserve_all_environments'] ?? false,
                ] + (isset($input['resource_plan']) ? ['resource_plan' => $input['resource_plan']] : []);

                return Http::response($remote[$input['slug']], 202);
            }
            $parts = explode('/', trim($path, '/'));
            $slug = $parts[2] ?? '';
            if (($parts[3] ?? null) === 'environment-config') {
                return Http::response(['configured' => true, 'environments' => ['development'], 'pending' => []]);
            }
            if ($request->method() === 'DELETE') {
                unset($remote[$slug]);

                return Http::response(['status' => 'deleted']);
            }
            if (in_array($parts[3] ?? null, ['start', 'stop'], true)) {
                $remote[$slug]['status'] = $parts[3] === 'start' ? 'ready' : 'stopped';
            }

            return Http::response($remote[$slug] ?? ['message' => 'Not found'], isset($remote[$slug]) ? 200 : 404);
        });
        $this->withToken(ApiToken::issue('Provisioner', ['sites:write'], $organization->id)['secret']);
        $input = ['title' => 'API site', 'slug' => 'api-site', 'worker_connection_id' => $worker->id,
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'safe-site-password', 'password_confirmation' => 'safe-site-password', 'size_id' => 'basic',
            'uptime_enabled' => true];
        $unassigned = $this->worker('Unassigned');
        $this->postJson('/api/v1/sites', array_replace($input, ['worker_connection_id' => $unassigned->id]))->assertNotFound();
        $this->postJson('/api/v1/sites', array_replace($input, ['size_id' => 'missing']))->assertUnprocessable()->assertJsonValidationErrors('size_id');
        $this->postJson('/api/v1/sites', $input + ['resource_disk_mb' => 0])->assertUnprocessable()->assertJsonValidationErrors('resource_disk_mb');
        $capacityAvailable = false;
        $this->postJson('/api/v1/sites', $input)->assertUnprocessable()->assertJsonValidationErrors('resources');
        $this->assertDatabaseCount('sites', 0);
        $capacityAvailable = true;
        $catalog = EnvironmentSizes::defaults();
        $catalog['development'][0]['disk_mb'] = 100;
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->environment_sizes = $catalog;
        $settings->saveOrFail();
        $this->postJson('/api/v1/sites', $input)->assertUnprocessable()->assertJsonValidationErrors('resource_disk_mb');
        $this->assertDatabaseCount('sites', 0);
        $settings->update(['environment_sizes' => null]);
        $siteId = $this->postJson('/api/v1/sites', $input)->assertAccepted()
            ->assertJsonPath('data.organization_id', $organization->id)->assertDontSee('safe-site-password')
            ->assertJsonPath('data.environments.0.size_snapshot.name', 'Basic')
            ->assertJsonPath('data.environments.0.size_snapshot.id', 'basic')
            ->assertJsonPath('data.environments.0.uptime_enabled', true)
            ->assertJsonPath('data.environments.0.uptime_state', 'pending')->json('data.id');
        $site = Site::findOrFail($siteId);
        $root = $site->rootEnvironment;
        $base = "/api/v1/sites/{$siteId}/environments";
        $this->postJson($base, ['name' => 'staging', 'worker_connection_id' => $unassigned->id, 'size_id' => 'basic'])->assertNotFound();
        $capacityAvailable = false;
        $this->postJson($base, $input + ['name' => 'staging'])->assertUnprocessable()->assertJsonValidationErrors('resources');
        $this->assertSame(1, $site->environments()->count());
        $capacityAvailable = true;
        $childId = $this->postJson($base, $input + ['name' => 'staging'])->assertAccepted()
            ->assertJsonPath('data.size_snapshot.name', 'Basic')
            ->assertJsonPath('data.size_snapshot.id', 'basic')
            ->assertJsonPath('data.uptime_enabled', true)->assertJsonPath('data.uptime_state', 'pending')->json('data.id');
        $child = $site->environments()->findOrFail($childId);
        $this->postJson("$base/{$childId}/lifecycle", ['action' => 'stop'])->assertOk()->assertJsonPath('data.status', 'stopped');
        $this->postJson("$base/{$childId}/lifecycle", ['action' => 'start'])->assertOk()->assertJsonPath('data.status', 'ready');
        $this->deleteJson("/api/v1/sites/{$siteId}", ['confirmation' => 'api-site'])->assertConflict();
        $this->deleteJson("$base/{$childId}", ['confirmation' => 'wrong'])->assertUnprocessable();
        $this->deleteJson("$base/{$childId}", ['confirmation' => $child->worker_site_slug])->assertOk();
        $this->assertModelMissing($child);
        $this->deleteJson("/api/v1/sites/{$siteId}", ['confirmation' => 'api-site'])->assertOk();
        $this->assertModelMissing($site);
        $this->assertModelMissing($root);
        $this->assertSame([], $remote);
        $this->assertSame(2, WebhookEvent::where('type', 'environment.provisioned')->count());
        $this->assertSame(1, WebhookEvent::where('type', 'environment.stopped')->count());
        $this->assertSame(1, WebhookEvent::where('type', 'environment.started')->count());
        $this->assertSame(2, WebhookEvent::where('type', 'environment.deleted')->count());
        $this->assertStringNotContainsString('safe-site-password', WebhookEvent::all()->toJson());
    }

    public function test_uncertain_api_lifecycle_keeps_its_durable_fence_and_returns_an_error(): void
    {
        $worker = $this->worker('Assigned');
        $site = Site::create(['application' => 'meros', 'slug' => 'uncertain', 'title' => 'Uncertain']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'uncertain',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'status' => 'ready', 'url' => 'http://localhost:45678', 'port' => 45678,
            'resource_allocation' => ResourceAllocations::defaults('development')]);
        $attempts = 0;
        (new WebhookEndpoint(['label' => 'Client', 'url' => 'https://1.1.1.1/webhooks',
            'events' => WebhookEndpoint::EVENTS]))->forceFill(['signing_secret' => 'test-only-signing-secret'])->save();
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('timeout');
        });
        $this->withToken(ApiToken::issue('Lifecycle', ['sites:write'])['secret']);
        $this->postJson("/api/v1/sites/{$site->id}/environments/{$environment->id}/lifecycle", ['action' => 'stop'])
            ->assertConflict()->assertJsonStructure(['message', 'errors' => ['worker']]);
        $this->assertSame('stop', $environment->fresh()->worker_action_pending);
        $this->assertSame('ready', $environment->fresh()->status);
        $this->assertSame(1, $attempts);
        $event = WebhookEvent::query()->sole();
        $this->assertSame('environment.operation_unconfirmed', $event->type);
        $this->assertTrue($event->payload['data']['needs_reconciliation']);
        $this->assertSame('stop', $event->payload['data']['action']);
    }

    public function test_deleting_an_organization_revokes_its_tokens_instead_of_making_them_portal_wide(): void
    {
        $organization = Organization::create(['name' => 'Disposable', 'slug' => 'disposable']);
        $issued = ApiToken::issue('Organisation-owned', ['organizations:write', 'sites:read'], $organization->id);
        $this->withToken($issued['secret']);
        $this->deleteJson("/api/v1/organizations/{$organization->id}", ['confirmation' => 'disposable'])->assertOk();
        $this->assertModelMissing($issued['token']);
        $this->getJson('/api/v1/sites')->assertUnauthorized();
    }

    public function test_read_permissions_cannot_mutate_resources_and_unsupported_scopes_are_rejected(): void
    {
        $this->withToken(ApiToken::issue('Read only', ['organizations:read', 'sites:read', 'users:read'])['secret']);
        $this->postJson('/api/v1/sites', [])->assertForbidden();
        $this->postJson('/api/v1/organizations', [])->assertForbidden();
        $this->postJson('/api/v1/users', [])->assertForbidden();
        $site = (string) Str::ulid();
        $this->putJson("/api/v1/sites/{$site}/environments/1/address", [])->assertForbidden();
        $this->deleteJson("/api/v1/sites/{$site}/environments/1", [])->assertForbidden();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson('/settings/api', ['label' => 'Worker writer', 'permissions' => ['workers' => 'write']])->assertCreated();
        $this->postJson('/settings/api', ['label' => 'Empty', 'permissions' => ['sites' => 'none']])->assertUnprocessable();
    }

    /**
     * Create a registered worker without any network calls.
     *
     * @param  string  $name  The display name.
     * @return WorkerConnection
     */
    private function worker(string $name): WorkerConnection
    {
        return WorkerConnection::create(['name' => $name, 'url' => 'https://worker.example.test', 'token' => 'private-worker-secret-'.str_repeat('w', 32)]);
    }
}
