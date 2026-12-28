<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerBundleBuild;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class WorkerRegistryTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        $this->signInManager();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
        ]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * Worker pages link their parent and identify the current page in the breadcrumb.
     *
     * @return void
     */
    public function test_worker_pages_show_consistent_breadcrumbs(): void
    {
        $worker = WorkerConnection::create(['name' => 'Local Development Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $breadcrumb = '<nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.route('workers.index').'" wire:navigate>Worker connections</a> / <span aria-current="page">Local Development Worker</span></nav>';

        $this->get(route('workers.show', $worker))->assertOk()->assertSee($breadcrumb, false);
        $this->get(route('workers.edit', $worker))->assertOk()->assertSee($breadcrumb, false);
        $this->get(route('workers.create'))->assertOk()->assertSee('<span aria-current="page">Add a worker</span>', false);
    }

    public function test_multiple_connections_are_encrypted_in_the_shared_database_and_never_displayed(): void
    {
        $token = str_repeat('secret-A', 6);
        $this->post('/workers', ['name' => 'East', 'url' => 'https://east.example', 'password' => $token])
            ->assertRedirect('/workers');
        $this->post('/workers', ['name' => 'West', 'url' => 'http://127.0.0.1:8081', 'password' => str_repeat('b', 32)])
            ->assertRedirect('/workers');

        $worker = WorkerConnection::where('name', 'East')->firstOrFail();
        $stored = DB::connection()->table('worker_connections')->where('id', $worker->id)->value('token');
        $this->assertNotSame($token, $stored);
        $this->assertStringNotContainsString($token, $stored);
        $this->assertSame($token, $worker->token);
        $this->assertArrayNotHasKey('token', $worker->toArray());
        $this->assertTrue(Schema::hasTable('worker_connections'));
        $this->get('/workers')->assertOk()->assertSee('East')->assertSee('West')->assertDontSee($token);
        $this->get("/workers/{$worker->id}/edit")->assertOk()->assertDontSee($token);
    }

    public function test_validation_rejects_unsafe_urls_and_never_flashes_tokens(): void
    {
        $token = str_repeat('private-token-', 3);
        foreach ([
            'http://worker.example',
            'https://name:password@worker.example',
            'https://worker.example/?token=exposed',
            'https://worker.example/#fragment',
            "https://worker.example/\nmalicious",
        ] as $url) {
            $this->post('/workers', ['name' => 'Worker', 'url' => $url, 'password' => $token])
                ->assertSessionHasErrors('url');
            $this->assertNull(session('_old_input.password'));
        }
        $this->post('/workers', ['name' => 'Worker', 'url' => 'https://worker.example', 'password' => 'short'])
            ->assertSessionHasErrors('password');
        $this->assertSame(0, WorkerConnection::count());
    }

    public function test_edit_keeps_token_only_for_same_url_and_rotates_it_when_requested(): void
    {
        $worker = WorkerConnection::create(['name' => 'East', 'url' => 'https://east.example', 'token' => str_repeat('a', 32)]);
        $this->put("/workers/{$worker->id}", ['name' => 'Renamed', 'url' => 'https://east.example', 'password' => ''])
            ->assertRedirect('/workers');
        $this->assertSame(str_repeat('a', 32), $worker->fresh()->token);
        $this->put("/workers/{$worker->id}", ['name' => 'Renamed', 'url' => 'https://other.example', 'password' => ''])
            ->assertSessionHasErrors('password');
        $this->assertSame('https://east.example', $worker->fresh()->url);
        $this->put("/workers/{$worker->id}", ['name' => 'Renamed', 'url' => 'https://other.example', 'password' => str_repeat('b', 32)])
            ->assertRedirect('/workers');
        $this->assertSame(str_repeat('b', 32), $worker->fresh()->token);
        $this->assertSame('https://other.example', $worker->fresh()->url);
    }

    public function test_testing_uses_each_saved_connection_and_surfaces_failures(): void
    {
        $first = WorkerConnection::create(['name' => 'First', 'url' => 'https://first.example', 'token' => str_repeat('a', 32)]);
        $second = WorkerConnection::create(['name' => 'Second', 'url' => 'https://second.example', 'token' => str_repeat('b', 32)]);
        Http::fake([
            'first.example/*' => Http::response(['service' => 'aeris-worker', 'api_version' => '1']),
            'second.example/*' => Http::response([], 401),
        ]);
        $this->post("/workers/{$first->id}/check")->assertSessionHas('status', 'Worker connection verified.');
        $this->post("/workers/{$second->id}/check")->assertSessionHasErrors('worker');
        Http::assertSent(fn ($request) => $request->url() === 'https://first.example/v1/worker'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32)));
        Http::assertSent(fn ($request) => $request->url() === 'https://second.example/v1/worker'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('b', 32)));
        $this->get('/workers')->assertDontSee(str_repeat('b', 32));
    }

    public function test_connection_removal_does_not_contact_a_worker(): void
    {
        $worker = WorkerConnection::create(['name' => 'First', 'url' => 'https://first.example', 'token' => str_repeat('a', 32)]);
        Http::fake();
        $this->delete("/workers/{$worker->id}")->assertRedirect('/workers');
        $this->assertSame(0, WorkerConnection::count());
        Http::assertNothingSent();
    }

    public function test_assigned_connection_cannot_be_removed_or_repointed_but_can_rotate_token(): void
    {
        $worker = WorkerConnection::create(['name' => 'First', 'url' => 'https://first.example', 'token' => str_repeat('a', 32)]);
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id, 'status' => 'ready']);
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $this->put("/workers/{$worker->id}", ['name' => 'First', 'url' => 'https://other.example', 'password' => str_repeat('b', 32)])
            ->assertSessionHasErrors('url');
        $this->assertSame('https://first.example', $worker->fresh()->url);
        $this->put("/workers/{$worker->id}", ['name' => 'Renamed', 'url' => 'https://first.example', 'password' => str_repeat('c', 32)])
            ->assertRedirect('/workers');
        $this->assertSame(str_repeat('c', 32), $worker->fresh()->token);
    }

    public function test_pending_backups_bundles_and_updates_prevent_connection_removal(): void
    {
        $worker = WorkerConnection::create(['name' => 'First', 'url' => 'https://first.example', 'token' => str_repeat('a', 32)]);
        $backup = SiteBackup::create(['worker_connection_id' => $worker->id, 'site_slug' => 'site',
            'worker_site_slug' => 'site', 'environment' => 'development', 'state' => 'failed']);
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $backup->update(['state' => 'ready', 'worker_cleanup_pending' => true]);
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $backup->update(['worker_cleanup_pending' => false]);
        $build = WorkerBundleBuild::create(['portal_user_id' => User::firstOrFail()->id, 'worker_connection_id' => $worker->id,
            'parameters' => [], 'state' => 'ready', 'expires_at' => now()->addMinute()]);
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $build->update(['expires_at' => now()->subMinute()]);
        $worker->update(['update_state' => 'uncertain']);
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $worker->update(['update_state' => 'succeeded']);
        $this->delete("/workers/{$worker->id}")->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('worker_connections', ['id' => $worker->id]);
        $this->assertDatabaseHas('site_backups', ['id' => $backup->id, 'worker_connection_id' => null]);
    }

    public function test_bundle_download_links_are_limited_to_the_requester_and_unexpired_ready_builds(): void
    {
        $worker = WorkerConnection::create(['name' => 'First', 'url' => 'https://first.example', 'token' => str_repeat('a', 32)]);
        $owner = auth('web')->user();
        $build = WorkerBundleBuild::create(['portal_user_id' => $owner->id, 'worker_connection_id' => $worker->id,
            'parameters' => [], 'state' => 'ready', 'expires_at' => now()->addMinute()]);
        $url = route('workers.bundle.show', $build);

        foreach (['/workers', "/workers/{$worker->id}"] as $page) {
            $this->get($page)->assertOk()->assertSee($url)->assertSee('Download expires:');
        }

        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($other, 'web');
        foreach (['/workers', "/workers/{$worker->id}"] as $page) {
            $this->get($page)->assertOk()->assertDontSee($url);
        }
        $this->get($url)->assertNotFound();

        $this->actingAs($owner, 'web');
        $build->update(['expires_at' => now()->subSecond()]);
        foreach (['/workers', "/workers/{$worker->id}"] as $page) {
            $this->get($page)->assertOk()->assertDontSee($url);
        }
    }

    public function test_unfinished_recovery_protects_both_original_and_destination_workers(): void
    {
        $source = WorkerConnection::create(['name' => 'Source', 'url' => 'https://source.example', 'token' => str_repeat('a', 32)]);
        $destination = WorkerConnection::create(['name' => 'Destination', 'url' => 'https://destination.example', 'token' => str_repeat('b', 32)]);
        $recovery = SiteRecovery::create(['kind' => 'migration', 'state' => 'failed', 'destination_worker_id' => $destination->id,
            'environments' => [['worker_id' => $source->id]], 'routing' => []]);
        foreach ([$source, $destination] as $worker) {
            $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
            $this->put("/workers/{$worker->id}", ['name' => $worker->name, 'url' => 'https://other.example',
                'password' => str_repeat('c', 32)])->assertSessionHasErrors('url');
            $this->assertNotNull($worker->fresh());
        }

        $recovery->update(['state' => 'ready']);
        $this->delete("/workers/{$source->id}")->assertSessionHasNoErrors();
        $this->delete("/workers/{$destination->id}")->assertSessionHasNoErrors();
    }

    public function test_unfinished_sync_placement_protects_worker_if_environment_reference_is_missing(): void
    {
        $worker = WorkerConnection::create(['name' => 'First', 'url' => 'https://first.example', 'token' => str_repeat('a', 32)]);
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $sync = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging',
            'state' => 'failed', 'placement' => [['worker_connection_id' => $worker->id]]]);
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $sync->update(['state' => 'succeeded']);
        $this->delete("/workers/{$worker->id}")->assertSessionHasNoErrors();
    }

    public function test_worker_server_and_tags_are_descriptive_and_can_be_changed(): void
    {
        $this->post('/workers', [
            'name' => 'First', 'url' => 'https://first.example', 'password' => str_repeat('a', 32),
            'server_label' => 'Shared VM 1', 'tags' => 'Shared, uk, shared',
        ])->assertRedirect('/workers');
        $worker = WorkerConnection::firstOrFail();
        $this->assertSame('Shared VM 1', $worker->server_label);
        $this->assertSame(['shared', 'uk'], $worker->tags);
        $this->get('/workers')->assertSee('Shared VM 1')->assertSee('shared, uk');
        $this->get("/workers/{$worker->id}/edit")->assertSee('shared, uk');
        $this->put("/workers/{$worker->id}", [
            'name' => 'First', 'url' => 'https://first.example', 'password' => '',
            'server_label' => 'Dedicated VM', 'tags' => 'dedicated',
        ])->assertRedirect('/workers');
        $this->assertSame('Dedicated VM', $worker->fresh()->server_label);
        $this->assertSame(['dedicated'], $worker->fresh()->tags);
        $this->put("/workers/{$worker->id}", [
            'name' => 'First', 'url' => 'https://first.example', 'password' => '', 'tags' => 'valid, bad tag',
        ])->assertSessionHasErrors('tags');
        $this->assertSame(['dedicated'], $worker->fresh()->tags);
    }

    public function test_registry_is_local_authenticated_mfa_and_password_confirmation_protected(): void
    {
        auth('web')->logout();
        $this->get('/workers')->assertRedirect('/login');
        $this->post('/workers', [])->assertRedirect('/login');
        $this->signInManagerAgain();
        session()->forget('auth.password_confirmed_at');
        $this->get('/workers')->assertRedirect('/confirm-password');
        $this->post('/workers', [])->assertRedirect('/confirm-password');
        $this->requireManagementMfa(true);
        $this->get('/workers')->assertRedirect('/security');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/workers')->assertForbidden();
    }

    private function signInManagerAgain(): void
    {
        $this->actingAs(User::firstOrFail(), 'web');
    }
}
