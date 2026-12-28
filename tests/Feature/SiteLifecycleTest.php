<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class SiteLifecycleTest extends TestCase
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
            'services.aeris_worker.token' => str_repeat('a', 32),
        ]);
        WorkerConnection::create(['name' => 'Local', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('a', 32)]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_stop_remove_and_start_synchronize_worker_state(): void
    {
        $site = $this->site();
        foreach (['stop' => 'stopped', 'remove' => 'removed', 'start' => 'ready'] as $action => $status) {
            Http::fake(["127.0.0.1:8081/v1/sites/example/$action" => Http::response($this->workerSite($status))]);
            $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/lifecycle", ['action' => $action])->assertRedirect('/');
            $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => $status]);
            Http::assertSent(fn ($request) => $request->method() === 'POST'
                && $request->url() === "http://127.0.0.1:8081/v1/sites/example/$action"
                && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32)));
        }

        $this->assertDatabaseHas('sites', ['slug' => 'example']);
    }

    public function test_failed_or_invalid_operations_preserve_the_portal_record(): void
    {
        $site = $this->site();
        Http::fake(['127.0.0.1:8081/v1/sites/example/stop' => Http::response([], 409)]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/lifecycle", ['action' => 'stop'])->assertSessionHasErrors('worker');
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => 'ready']);
        Http::fake();
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/lifecycle", ['action' => 'delete'])->assertSessionHasErrors('action');
        Http::assertNothingSent();
    }

    public function test_permanent_deletion_requires_password_confirmation_and_matching_slug(): void
    {
        $site = $this->site();
        Http::fake(['127.0.0.1:8081/v1/sites/example' => Http::response(['status' => 'deleted'])]);
        session()->forget('auth.password_confirmed_at');
        $this->flushSession();
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'example'])->assertRedirect('/confirm-password');
        Http::assertNothingSent();

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        Http::assertNothingSent();
        $this->delete("/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'example'])
            ->assertRedirect("/organizations/{$site->organization_id}");
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && $request['confirmation'] === 'example');
        $this->assertDatabaseMissing('sites', ['slug' => 'example']);
        $this->assertDatabaseMissing('site_environments', ['worker_site_slug' => 'example']);
    }

    public function test_failed_deletion_preserves_the_site(): void
    {
        $site = $this->site();
        Http::fake(['127.0.0.1:8081/v1/sites/example' => Http::response([], 500)]);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertDatabaseHas('sites', ['slug' => 'example']);
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example']);
    }

    public function test_remote_lifecycle_and_delete_use_the_assigned_worker(): void
    {
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('b', 32)]);
        $organization = $this->organization();
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id,
            'worker_claim_confirmed' => true, 'port' => 8082, 'url' => 'http://localhost:8082', 'status' => 'ready']);
        Http::fake([
            'remote.example/v1/sites/example/stop' => Http::response($this->workerSite('stopped')),
            'remote.example/v1/sites/example' => Http::response(['status' => 'deleted']),
        ]);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/lifecycle", ['action' => 'stop'])->assertRedirect('/');
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $worker->id, 'status' => 'stopped']);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'example'])->assertRedirect("/organizations/{$site->organization_id}");
        $this->assertDatabaseMissing('sites', ['slug' => 'example']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://remote.example/v1/sites/example/stop'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('b', 32)));
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && $request->url() === 'https://remote.example/v1/sites/example'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('b', 32)));
    }

    public function test_unassigned_legacy_site_is_preserved_and_never_uses_default_worker(): void
    {
        $site = $this->site();
        $site->developmentEnvironment->update(['worker_connection_id' => null]);
        Http::fake();
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/lifecycle", ['action' => 'stop'])->assertNotFound();
        $this->assertModelExists($site);
        $this->assertDatabaseHas('site_environments', ['site_id' => $site->id, 'worker_connection_id' => null, 'status' => 'ready']);
        Http::assertNothingSent();
    }

    /**
     * Create the site owner with the local worker assigned.
     *
     * @return Organization Site owner.
     */
    private function organization(): Organization
    {
        $organization = Organization::create(['name' => 'Example organization', 'slug' => 'example-org']);
        $organization->workerAssignments()->create(['worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id')]);

        return $organization;
    }

    /**
     * Create a confirmed organization site on the local worker.
     *
     * @return Site Confirmed site.
     */
    private function site(): Site
    {
        $site = $this->organization()->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id'), 'worker_claim_confirmed' => true,
            'port' => 8082, 'url' => 'http://localhost:8082', 'status' => 'ready']);

        return Site::where('slug', 'example')->firstOrFail();
    }

    private function workerSite(string $status): array
    {
        return ['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 8082, 'url' => 'http://localhost:8082', 'status' => $status, 'error' => null];
    }
}
