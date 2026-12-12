<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Livewire\LocalSiteRecord;
use MM\Aeris\Sites\Livewire\SiteList;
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
            'aeris.allow_local_site_links' => true,
        ]);
        WorkerConnection::create(['name' => 'Local', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('a', 32)]);
    }

    public function test_stop_remove_and_start_synchronize_worker_state(): void
    {
        $site = $this->localSite();
        foreach (['stop' => 'stopped', 'remove' => 'removed', 'start' => 'ready'] as $action => $status) {
            Http::fake(["127.0.0.1:8081/v1/sites/example/$action" => Http::response($this->workerSite($status))]);
            $this->post("/sites/{$site->id}/lifecycle", ['action' => $action])->assertRedirect('/');
            $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => $status]);
            Http::assertSent(fn ($request) => $request->method() === 'POST'
                && $request->url() === "http://127.0.0.1:8081/v1/sites/example/$action"
                && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32)));
        }

        $this->assertDatabaseHas('sites', ['slug' => 'example']);
    }

    /**
     * Reconcile a failed observation with confirmed worker lifecycle results.
     *
     * @return void
     */
    public function test_failed_observation_allows_confirmed_local_lifecycle_results(): void
    {
        $site = $this->localSite();
        $workerStatus = 'ready';
        Http::fake(function () use (&$workerStatus) {
            return Http::response($this->workerSite($workerStatus));
        });
        foreach ([['stop', 'stopped'], ['remove', 'removed'], ['stop', 'failed']] as [$action, $status]) {
            $site->developmentEnvironment()->update(['status' => 'failed']);
            $workerStatus = $status;
            $this->post("/sites/{$site->id}/lifecycle", ['action' => $action])->assertRedirect('/')->assertSessionHasNoErrors();
            $this->assertSame($status, $site->developmentEnvironment->fresh()->status);
        }
        $site->developmentEnvironment()->update(['status' => 'failed']);
        $workerStatus = 'ready';
        $this->post("/sites/{$site->id}/lifecycle", ['action' => 'remove'])->assertSessionHasErrors('worker');
        $this->assertSame('failed', $site->developmentEnvironment->fresh()->status);
    }

    public function test_livewire_operation_updates_status_and_reports_worker_failure(): void
    {
        $site = $this->localSite();
        Http::fake([
            '127.0.0.1:8081/v1/sites/example/stop' => Http::response($this->workerSite('stopped')),
            '127.0.0.1:8081/v1/sites/example/start' => Http::response([], 409),
            '127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite('stopped')]),
        ]);
        Livewire::test(SiteList::class)->call('operate', $site->id, 'stop')
            ->assertHasNoErrors()->assertSee('Site operation completed.')->assertSee('stopped')
            ->call('operate', $site->id, 'start')->assertHasErrors('worker');
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8081/v1/sites/example/stop');
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => 'stopped']);
    }

    public function test_local_record_actions_update_status_and_report_failures_in_place(): void
    {
        $site = $this->localSite();
        Http::fake([
            '127.0.0.1:8081/v1/sites/example/stop' => Http::response($this->workerSite('stopped')),
            '127.0.0.1:8081/v1/sites/example/start' => Http::response([], 409),
        ]);
        $this->get("/sites/{$site->id}")->assertOk()
            ->assertSee('Open site')->assertSee('Stop containers')->assertSee('aria-label="Delete site: Development"', false)
            ->assertSee('href="'.route('sites.delete', $site).'"', false);
        Livewire::test(LocalSiteRecord::class, ['siteId' => $site->id])
            ->call('operate', $site->id, 'stop')->assertHasNoErrors()
            ->assertSee('Site operation completed.')->assertSee('stopped')->assertSee('Start containers')
            ->call('operate', $site->id, 'start')->assertHasErrors('worker')
            ->assertSee('The worker cannot perform this operation')->assertDontSee('Site operation completed.');
        Livewire::test(LocalSiteRecord::class, ['siteId' => $site->id])->call('operate', $site->id + 1, 'stop')->assertNotFound();
    }

    public function test_site_information_refresh_updates_title_and_url_and_survives_list_sync(): void
    {
        $site = $this->localSite();
        $updated = array_replace($this->workerSite('ready'), ['title' => 'Updated WordPress title', 'url' => 'https://site.example.test']);
        Http::fake([
            '127.0.0.1:8081/v1/sites/example/refresh-wordpress' => Http::response($updated),
            '127.0.0.1:8081/v1/sites' => Http::response([$updated]),
        ]);
        Livewire::test(LocalSiteRecord::class, ['siteId' => $site->id])
            ->assertSee('Update site information')->call('updateSiteInformation', $site->id)
            ->assertHasNoErrors()->assertSee('Updated WordPress title')
            ->assertSee('href="https://site.example.test/wp-admin/"', false)->assertSee('>running</span>', false);
        $this->assertDatabaseHas('sites', ['id' => $site->id, 'slug' => 'example', 'title' => 'Updated WordPress title']);
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'url' => 'https://site.example.test', 'port' => 8082]);
        Livewire::test(SiteList::class)->assertSee('Updated WordPress title')->assertDontSee('Update site information')
            ->call('updateSiteInformation', $site->id)->assertHasNoErrors()
            ->assertDontSee('href="https://site.example.test/wp-admin/"', false)->assertSee('>running</span>', false);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8081/v1/sites/example/refresh-wordpress');
    }

    public function test_site_information_refresh_rejects_mismatched_results_and_stopped_sites(): void
    {
        $site = $this->localSite();
        foreach ([['url' => 'http://localhost:12345'], ['port' => 12345, 'url' => 'https://site.example.test'], ['slug' => 'other']] as $invalid) {
            Http::fake(['127.0.0.1:8081/v1/sites/example/refresh-wordpress' => Http::response(array_replace($this->workerSite('ready'), $invalid))]);
            Livewire::test(LocalSiteRecord::class, ['siteId' => $site->id])
                ->call('updateSiteInformation', $site->id)->assertHasErrors('worker');
        }
        $this->assertDatabaseHas('sites', ['id' => $site->id, 'slug' => 'example', 'title' => 'Example']);
        $site->developmentEnvironment->update(['status' => 'stopped']);
        Http::fake();
        Livewire::test(LocalSiteRecord::class, ['siteId' => $site->id])
            ->assertDontSee('Update site information')->call('updateSiteInformation', $site->id)->assertHasErrors('worker');
        Http::assertNothingSent();
    }

    public function test_information_refresh_does_not_overwrite_a_concurrently_changed_environment(): void
    {
        $site = $this->localSite();
        Http::fake(function () use ($site) {
            $site->developmentEnvironment()->update(['url' => 'https://newer.example.test']);

            return Http::response(array_replace($this->workerSite('ready'), ['title' => 'Stale title', 'url' => 'https://stale.example.test']));
        });
        Livewire::test(LocalSiteRecord::class, ['siteId' => $site->id])
            ->call('updateSiteInformation', $site->id)->assertHasErrors('worker');
        $this->assertSame('Example', $site->fresh()->title);
        $this->assertSame('https://newer.example.test', $site->developmentEnvironment->fresh()->url);
    }

    public function test_livewire_cannot_operate_organization_sites(): void
    {
        $organization = Organization::create(['name' => 'Organization', 'slug' => 'org']);
        $site = $organization->sites()->create(['title' => 'Private', 'slug' => 'private']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'private', 'status' => 'ready']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([])]);

        Livewire::test(SiteList::class)->call('operate', $site->id, 'stop')->assertNotFound();
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_livewire_operations_use_the_assigned_worker(): void
    {
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('b', 32)]);
        $site = Site::create(['slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id, 'status' => 'ready']);
        Http::fake([
            '127.0.0.1:8081/v1/sites' => Http::response([]),
            'remote.example/v1/sites' => Http::response([$this->workerSite('stopped')]),
            'remote.example/v1/sites/example/stop' => Http::response($this->workerSite('stopped')),
        ]);
        Livewire::test(SiteList::class)->call('operate', $site->id, 'stop')->assertHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://remote.example/v1/sites/example/stop'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('b', 32)));
    }

    public function test_real_livewire_action_requires_management_authentication(): void
    {
        $site = $this->localSite();
        $status = 'ready';
        Http::fake(function ($request) use (&$status) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/stop')) {
                $status = 'stopped';

                return Http::response($this->workerSite($status));
            }

            return Http::response([$this->workerSite($status)]);
        });
        $page = $this->get('/')->assertOk()->assertSee('wire:snapshot', false);
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches);
        $payload = ['components' => [[
            'snapshot' => html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5),
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'operate', 'params' => [$site->id, 'stop']]],
        ]]];

        $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', $payload)
            ->assertOk()->assertSee('Site operation completed.');
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => 'stopped']);
        auth('web')->logout();
        $this->postJson('/livewire/update', $payload)->assertUnauthorized();
    }

    public function test_failed_or_invalid_operations_preserve_the_portal_record(): void
    {
        $site = $this->localSite();
        Http::fake(['127.0.0.1:8081/v1/sites/example/stop' => Http::response([], 409)]);
        $this->post("/sites/{$site->id}/lifecycle", ['action' => 'stop'])->assertSessionHasErrors('worker');
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => 'ready']);
        Http::fake();
        $this->post("/sites/{$site->id}/lifecycle", ['action' => 'delete'])->assertSessionHasErrors('action');
        Http::assertNothingSent();
    }

    public function test_permanent_deletion_requires_password_confirmation_and_matching_slug(): void
    {
        $site = $this->localSite();
        Http::fake(['127.0.0.1:8081/v1/sites/example' => Http::response(['status' => 'deleted'])]);
        $this->get("/sites/{$site->id}/delete")->assertRedirect('/confirm-password');
        $this->delete("/sites/{$site->id}", ['confirmation' => 'example'])->assertRedirect('/confirm-password');
        Http::assertNothingSent();

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/sites/{$site->id}/delete")->assertOk()->assertSee('permanently deletes');
        $this->delete("/sites/{$site->id}", ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        Http::assertNothingSent();
        $this->delete("/sites/{$site->id}", ['confirmation' => 'example'])->assertRedirect('/');
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && $request['confirmation'] === 'example');
        $this->assertDatabaseMissing('sites', ['slug' => 'example']);
        $this->assertDatabaseMissing('site_environments', ['worker_site_slug' => 'example']);
    }

    public function test_failed_deletion_and_organization_owned_sites_are_never_removed(): void
    {
        $site = $this->localSite();
        Http::fake(['127.0.0.1:8081/v1/sites/example' => Http::response([], 500)]);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/sites/{$site->id}", ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertDatabaseHas('sites', ['slug' => 'example']);
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example']);

        $site->organization_id = Organization::create(['name' => 'Organization', 'slug' => 'org'])->id;
        $site->save();
        Http::fake();
        $this->post("/sites/{$site->id}/lifecycle", ['action' => 'stop'])->assertNotFound();
        $this->delete("/sites/{$site->id}", ['confirmation' => 'example'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_sites_missing_from_worker_are_preserved_and_marked_missing(): void
    {
        $this->localSite();
        Http::fakeSequence()->push([])->push([$this->workerSite('ready')]);
        $this->get('/')->assertOk()->assertSee('The worker no longer reports this site. Its Aeris record has been kept.');
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => 'missing']);
        $this->get('/')->assertOk()->assertDontSee('Open site')->assertSee('Example');
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => 'ready']);
    }

    public function test_remote_lifecycle_and_delete_use_the_assigned_worker(): void
    {
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('b', 32)]);
        $site = Site::create(['slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id, 'status' => 'ready']);
        Http::fake([
            'remote.example/v1/sites/example/stop' => Http::response($this->workerSite('stopped')),
            'remote.example/v1/sites/example' => Http::response(['status' => 'deleted']),
        ]);
        $this->post("/sites/{$site->id}/lifecycle", ['action' => 'stop'])->assertRedirect('/');
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $worker->id, 'status' => 'stopped']);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/sites/{$site->id}", ['confirmation' => 'example'])->assertRedirect('/');
        $this->assertDatabaseMissing('sites', ['slug' => 'example']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://remote.example/v1/sites/example/stop'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('b', 32)));
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && $request->url() === 'https://remote.example/v1/sites/example'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('b', 32)));
    }

    public function test_unassigned_legacy_site_is_preserved_and_never_uses_default_worker(): void
    {
        $site = $this->localSite();
        $site->developmentEnvironment->update(['worker_connection_id' => null]);
        Http::fake();
        $this->post("/sites/{$site->id}/lifecycle", ['action' => 'stop'])
            ->assertRedirect()->assertSessionHasErrors('worker');
        $this->assertModelExists($site);
        $this->assertDatabaseHas('site_environments', ['site_id' => $site->id, 'worker_connection_id' => null, 'status' => 'ready']);
        Http::assertNothingSent();
    }

    private function localSite(): Site
    {
        $site = Site::create(['slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id'),
            'port' => 8082, 'url' => 'http://localhost:8082', 'status' => 'ready']);

        return Site::where('slug', 'example')->firstOrFail();
    }

    private function workerSite(string $status): array
    {
        return ['slug' => 'example', 'title' => 'Example', 'port' => 8082, 'url' => 'http://localhost:8082', 'status' => $status, 'error' => null];
    }
}
