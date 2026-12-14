<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use MM\Aeris\Demos\Services\DemoFeature;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Features\Features;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareHostnameConflict;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareSettingsLock;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Livewire\CreateLocalSiteForm;
use MM\Aeris\Sites\Livewire\SiteList;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\CreateLocalSite;
use MM\Aeris\Sites\Services\LocalSiteRegistry;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class SiteManagementTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeWorkerCapacity();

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

    public function test_creation_sends_the_password_only_to_the_worker(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => function () {
            $this->assertFalse(Cache::lock('cloudflare-integration-settings', 10)->get());

            return Http::response($this->workerSite(), 202);
        }]);

        $response = $this->post('/sites', $this->siteInput());

        $response->assertRedirect('/');
        $this->assertDatabaseHas('sites', ['slug' => 'example']);
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'name' => 'development', 'status' => 'provisioning']);
        $this->assertStringNotContainsString('example-password', json_encode(Site::first()->toArray()));
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32))
            && $request['admin_password'] === 'example-password'
            && $request['port'] === 8082);
    }

    /**
     * Exercise local creation and updates with an operator-selected location.
     *
     * @return void
     */
    public function test_local_backup_location_is_validated_persisted_and_can_be_changed(): void
    {
        $storage = Mockery::mock(CloudflareR2Storage::class)->makePartial();
        $storage->shouldReceive('owns')->andReturnUsing(fn (string $handle): bool => str_starts_with($handle, 'aeris-r2:'));
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris', 'default_backup_location' => 'aeris-r2:one']);
        $storage->shouldReceive('verifiedLocations')->andReturn(['aeris-r2:one' => 'Private bucket']);
        $this->app->instance(CloudflareR2Storage::class, $storage);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => [
            'connected' => true, 'storage_enabled' => true,
        ]]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/sites/create')->assertOk()->assertSee('Private bucket')->assertSee('name="backup_location"', false);
        $this->post('/sites', $this->siteInput() + ['backup_location' => 'aeris-r2:missing'])->assertSessionHasErrors('backup_location');
        Http::assertNothingSent();
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response($this->workerSite(), 202)]);
        $this->post('/sites', $this->siteInput())->assertSessionHasNoErrors();
        $site = Site::firstOrFail();
        $this->assertSame('aeris-r2:one', $site->backup_location);
        $page = new \DOMDocument;
        $page->loadHTML($this->get("/sites/{$site->id}")->assertOk()->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($page);
        $this->assertSame(1, $xpath->query('//*[@id="backups"]//button[normalize-space()="Set backup location"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="backups"]//dialog//select[@name="backup_location"]/option[@selected][@value="aeris-r2:one"]')->length);
        $this->assertSame(1, $xpath->query('//select[@name="backup_location"]')->length);
        $this->put("/sites/{$site->id}/backup-location", ['backup_location' => 'aeris-r2:missing'])->assertSessionHasErrors('backup_location');
        $this->assertSame('aeris-r2:one', $site->fresh()->backup_location);
        $this->put("/sites/{$site->id}/backup-location", ['backup_location' => 'aeris'])->assertSessionHasNoErrors();
        $this->assertSame('aeris', $site->fresh()->backup_location);
        $site->update(['backup_location' => null]);
        $this->get("/sites/{$site->id}")->assertOk()->assertSee('value="aeris-r2:one" selected', false);
        auth('web')->user()->update(['role' => PortalRole::ViewOnly]);
        $this->put("/sites/{$site->id}/backup-location", ['backup_location' => 'aeris'])->assertForbidden();
        $this->assertNull($site->fresh()->backup_location);
    }

    /**
     * Persist the selected location instead of the configured default.
     *
     * @return void
     */
    public function test_local_creation_persists_the_operator_selected_location(): void
    {
        $storage = Mockery::mock(CloudflareR2Storage::class)->makePartial();
        $storage->shouldReceive('owns')->andReturnUsing(fn (string $handle): bool => str_starts_with($handle, 'aeris-r2:'));
        $storage->shouldReceive('verifiedLocations')->andReturn(['aeris-r2:one' => 'Private bucket']);
        $this->app->instance(CloudflareR2Storage::class, $storage);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => [
            'connected' => true, 'storage_enabled' => true,
        ]]);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response($this->workerSite(), 202)]);

        $this->post('/sites', $this->siteInput() + ['backup_location' => 'aeris-r2:one'])->assertSessionHasNoErrors();
        $this->assertSame('aeris-r2:one', Site::firstOrFail()->backup_location);
        $other = Cache::lock('cloudflare-integration-settings', 10);
        $this->assertTrue($other->get());
        $other->release();
    }

    /**
     * Keep settings locked through nested transactions and release at the outer scope.
     *
     * @return void
     */
    public function test_cloudflare_settings_lock_survives_nested_commit_and_releases_on_commit_or_rollback(): void
    {
        foreach (['commit', 'rollBack'] as $finish) {
            app(CloudflareSettingsLock::class)->synchronized(function () use ($finish): void {
                DB::beginTransaction();
                app(CloudflareSettingsLock::class)->transaction(function (): void {
                    $this->assertFalse(Cache::lock('cloudflare-integration-settings', 10)->get());
                });
                $this->assertFalse(Cache::lock('cloudflare-integration-settings', 10)->get());
                DB::$finish();
                $this->assertFalse(Cache::lock('cloudflare-integration-settings', 10)->get());
            });
            $other = Cache::lock('cloudflare-integration-settings', 10);
            $this->assertTrue($other->get());
            $other->release();
        }
        try {
            app(CloudflareSettingsLock::class)->transaction(fn () => throw new \RuntimeException('rollback'));
            $this->fail('The failed transaction must throw.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('rollback', $exception->getMessage());
        }
        $other = Cache::lock('cloudflare-integration-settings', 10);
        $this->assertTrue($other->get());
        $other->release();
    }

    /**
     * An earlier failing commit callback must not leave the settings lock held.
     *
     * @return void
     */
    public function test_cloudflare_settings_lock_releases_when_an_earlier_commit_callback_throws(): void
    {
        $connection = DB::connection();
        try {
            app(CloudflareSettingsLock::class)->synchronized(function () use ($connection): void {
                $connection->beginTransaction();
                $connection->transaction(function () use ($connection): void {
                    $connection->afterCommit(fn () => throw new \RuntimeException('earlier callback'));
                });
                app(CloudflareSettingsLock::class)->transaction(fn () => null);
                $connection->commit();
            });
            $this->fail('The earlier commit callback must throw.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('earlier callback', $exception->getMessage());
        }
        $other = Cache::lock('cloudflare-integration-settings', 10);
        $this->assertTrue($other->get(), 'The lock must be released even when an earlier callback fails.');
        $other->release();
    }

    /**
     * Refuse R2 assignments during cleanup and after account disconnection.
     *
     * @return void
     */
    public function test_unavailable_cloudflare_state_rejects_site_location_assignments(): void
    {
        $storage = Mockery::mock(CloudflareR2Storage::class)->makePartial();
        $storage->shouldReceive('owns')->andReturnUsing(fn (string $handle): bool => str_starts_with($handle, 'aeris-r2:'));
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris', 'default_backup_location' => 'aeris-r2:one']);
        $storage->shouldReceive('verifiedLocations')->andReturn(['aeris-r2:one' => 'Private bucket']);
        $this->app->instance(CloudflareR2Storage::class, $storage);
        $integration = Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => [
            'connected' => true, 'storage_enabled' => true, 'cleanup_pending' => true,
        ]]);
        $site = Site::create(['slug' => 'existing', 'title' => 'Existing', 'backup_location' => 'aeris']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->put("/sites/{$site->id}/backup-location", ['backup_location' => 'aeris-r2:one'])->assertSessionHasErrors('backup_location');
        $this->post('/sites', $this->siteInput())->assertSessionHasErrors('backup_location');
        $integration->update(['settings' => ['connected' => false, 'storage_enabled' => true]]);
        $this->put("/sites/{$site->id}/backup-location", ['backup_location' => 'aeris-r2:one'])->assertSessionHasErrors('backup_location');
        $this->assertSame('aeris', $site->fresh()->backup_location);
    }

    /**
     * Reject a location that becomes unavailable after initial validation.
     *
     * @return void
     */
    public function test_site_creation_rechecks_location_after_the_initial_validation(): void
    {
        $integration = Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => [
            'connected' => true, 'storage_enabled' => true,
        ]]);
        $storage = Mockery::mock(CloudflareR2Storage::class)->makePartial();
        $storage->shouldReceive('owns')->andReturnUsing(fn (string $handle): bool => str_starts_with($handle, 'aeris-r2:'));
        $storage->shouldReceive('verifiedLocations')->andReturnUsing(function () use ($integration): array {
            $integration->update(['settings' => array_replace($integration->settings, ['cleanup_pending' => true])]);

            return ['aeris-r2:one' => 'Private bucket'];
        });
        $this->app->instance(CloudflareR2Storage::class, $storage);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response($this->workerSite(), 202)]);

        $this->post('/sites', $this->siteInput() + ['backup_location' => 'aeris-r2:one'])->assertSessionHasErrors('backup_location');
        $this->assertDatabaseCount('sites', 0);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/sites'));
    }

    /**
     * Validate and persist filtered site fields without sending them to a worker.
     *
     * @return void
     */
    public function test_filtered_site_fields_validate_before_provisioning_and_save_atomically(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->string('customer_reference')->nullable());
        app(Features::class)->addFilter('forms.site.fields', fn (array $fields): array => $fields + [
            'customer_reference' => ['label' => 'Customer reference', 'rules' => ['required', 'string', 'max:40']],
        ]);
        $this->post('/sites', $this->siteInput())->assertSessionHasErrors('customer_reference');
        Http::assertNothingSent();
        $this->assertDatabaseCount('sites', 0);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response($this->workerSite(), 202)]);
        $this->post('/sites', $this->siteInput() + ['customer_reference' => 'Customer 7'])->assertRedirect('/');
        $this->assertDatabaseHas('sites', ['slug' => 'example', 'customer_reference' => 'Customer 7']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/sites')
            && ! array_key_exists('customer_reference', $request->data()));
    }

    /**
     * Reject occupied explicit and repository-derived names before worker calls.
     *
     * @return void
     */
    public function test_duplicate_short_names_are_reported_without_provisioning(): void
    {
        Site::create(['slug' => 'example', 'title' => 'Existing']);
        foreach ([
            $this->siteInput(),
            array_replace($this->siteInput(), ['theme_source' => 'git', 'theme_repository' => 'https://github.com/example/example.git']),
        ] as $input) {
            $field = ($input['theme_source'] ?? null) === 'git' ? 'theme_repository' : 'slug';
            $this->post('/sites', $input)->assertSessionHasErrors([$field => 'This short name is already in use. Choose another name.']);
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('sites', 1);
        $this->assertDatabaseCount('site_environments', 0);
    }

    /**
     * Explain a late DNS collision without losing the accepted site reservation.
     *
     * @return void
     */
    public function test_late_cloudflare_hostname_collision_is_reported_without_recreating_the_site(): void
    {
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->twice()->andReturn('https://example.example.test');
        $routing->shouldReceive('ensureWorkerTunnel')->once();
        $routing->shouldReceive('publishSite')->once()->andThrow(new CloudflareHostnameConflict('This hostname is already in use. Existing DNS records were not changed.'));
        $this->app->instance(CloudflareRouting::class, $routing);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response(array_replace($this->workerSite(), ['url' => 'https://example.example.test']), 202)]);
        $this->post('/sites', $this->siteInput())->assertSessionHasErrors([
            'worker' => 'This hostname is already in use. Existing DNS records were not changed. Site creation was accepted, but Cloudflare routing could not be confirmed. Do not create the site again.',
        ]);
        $this->assertDatabaseCount('sites', 1);
        $this->assertTrue(Site::firstOrFail()->rootEnvironment->worker_claim_confirmed);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/sites'));
    }

    /**
     * Reserve a single demo source before sending credentials to the worker.
     *
     * @return void
     */
    public function test_demo_source_is_reserved_and_uncertain_creation_cannot_be_retried_as_a_new_source(): void
    {
        PortalSetting::current()->fill(['demo_site_enabled' => true, 'local_site_creation_enabled' => false])->saveOrFail();
        $feature = Mockery::mock(DemoFeature::class);
        $feature->shouldReceive('assertCloudflareReady')->twice();
        $this->app->instance(DemoFeature::class, $feature);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->twice()->andReturn('https://example.example.test');
        $routing->shouldReceive('ensureWorkerTunnel')->once();
        $this->app->instance(CloudflareRouting::class, $routing);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([], 503)]);

        $this->post('/settings/demo/source', $this->siteInput())
            ->assertRedirect(route('settings.demo'))->assertSessionHasErrors('worker');
        $site = Site::where('slug', 'example')->firstOrFail();
        $this->assertSame($site->id, PortalSetting::current()->demo_source_site_id);
        $this->assertFalse($site->rootEnvironment->worker_claim_confirmed);
        $this->get('/settings/demo')->assertOk()->assertSee(route('sites.show', $site), false)
            ->assertDontSee('Provision demo source');
        Http::assertSentCount(2);
        try {
            app(CreateLocalSite::class)->create(array_replace($this->siteInput(), ['slug' => 'second']), app(LocalSiteRegistry::class), true);
            $this->fail('A second source should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('site', $exception->errors());
        }
        Http::assertSentCount(2);
    }

    /**
     * Provision the source as a routed development site even when local creation is disabled.
     *
     * @return void
     */
    public function test_demo_source_creation_uses_selected_worker_and_publishes_its_route(): void
    {
        PortalSetting::current()->fill(['demo_site_enabled' => true, 'local_site_creation_enabled' => false])->saveOrFail();
        $feature = Mockery::mock(DemoFeature::class);
        $feature->shouldReceive('assertCloudflareReady')->once();
        $this->app->instance(DemoFeature::class, $feature);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->twice()->andReturn('https://example.example.test');
        $routing->shouldReceive('ensureWorkerTunnel')->once();
        $routing->shouldReceive('publishSite')->once();
        $this->app->instance(CloudflareRouting::class, $routing);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response(array_replace($this->workerSite(), ['url' => 'https://example.example.test']), 202)]);

        $this->post('/settings/demo/source', $this->siteInput())->assertRedirect(route('settings.demo'))->assertSessionHasNoErrors();
        $site = Site::where('slug', 'example')->firstOrFail();
        $this->assertSame($site->id, PortalSetting::current()->demo_source_site_id);
        $this->assertSame('development', $site->rootEnvironment->name);
        $this->assertTrue($site->rootEnvironment->worker_claim_confirmed);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['managed_ingress'] === true && $request['public_url'] === 'https://example.example.test');
    }

    /**
     * Reject a source on a worker without Cloudflare routing before creating a reservation.
     *
     * @return void
     */
    public function test_demo_source_requires_a_cloudflare_enabled_worker(): void
    {
        PortalSetting::current()->fill(['demo_site_enabled' => true])->saveOrFail();
        $feature = Mockery::mock(DemoFeature::class);
        $feature->shouldReceive('assertCloudflareReady')->once();
        $this->app->instance(DemoFeature::class, $feature);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->once()->andReturnNull();
        $this->app->instance(CloudflareRouting::class, $routing);
        Http::fake();

        $this->post('/settings/demo/source', $this->siteInput())->assertSessionHasErrors('worker_connection_id');
        $this->assertNull(PortalSetting::current()->demo_source_site_id);
        $this->assertDatabaseCount('sites', 0);
    }

    /**
     * Commit the source reservation before making the worker request.
     *
     * @return void
     */
    public function test_demo_source_worker_request_is_outside_the_authorization_transaction(): void
    {
        PortalSetting::current()->fill(['demo_site_enabled' => true])->saveOrFail();
        $feature = Mockery::mock(DemoFeature::class);
        $feature->shouldReceive('assertCloudflareReady')->once();
        $this->app->instance(DemoFeature::class, $feature);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->twice()->andReturn('https://example.example.test');
        $routing->shouldReceive('ensureWorkerTunnel')->once();
        $this->app->instance(CloudflareRouting::class, $routing);
        $testTransactionLevel = DB::transactionLevel();
        Http::fake(['127.0.0.1:8081/v1/sites' => function () use ($testTransactionLevel) {
            $this->assertSame($testTransactionLevel, DB::transactionLevel());
            $this->assertNotNull(PortalSetting::current()->demo_source_site_id);

            return Http::response([], 503);
        }]);
        $this->post('/settings/demo/source', $this->siteInput())
            ->assertRedirect(route('settings.demo'))->assertSessionHasErrors('worker');
        $this->assertSame(Site::where('slug', 'example')->value('id'), PortalSetting::current()->demo_source_site_id);
    }

    /**
     * Only portal super administrators may provision the source.
     *
     * @return void
     */
    public function test_demo_source_creation_is_restricted_to_super_administrators(): void
    {
        PortalSetting::current()->fill(['demo_site_enabled' => true])->saveOrFail();
        $user = auth('web')->user();
        $user->role = PortalRole::ViewOnly;
        $user->saveOrFail();
        Http::fake();
        $this->post('/settings/demo/source', $this->siteInput())->assertForbidden();
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_configured_default_worker_is_selected_unless_the_user_chose_another(): void
    {
        $worker = WorkerConnection::create(['name' => 'Development worker', 'url' => 'http://127.0.0.1:8082', 'token' => str_repeat('b', 32)]);
        config(['aeris.local_default_worker' => $worker->name]);

        $this->get('/sites/create')->assertOk()->assertSee('<option value="'.$worker->id.'" selected>', false);
        $this->withSession(['_old_input' => ['worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id')]])
            ->get('/sites/create')->assertOk()->assertDontSee('<option value="'.$worker->id.'" selected>', false);

        config(['aeris.local_default_worker' => 'Missing worker']);
        $this->get('/sites/create')->assertOk()->assertDontSee('<option value="'.$worker->id.'" selected>', false);
    }

    public function test_disabling_creation_blocks_an_already_open_livewire_form(): void
    {
        Http::fake();
        $form = Livewire::test(CreateLocalSiteForm::class);
        PortalSetting::current()->fill(['local_site_creation_enabled' => false])->saveOrFail();

        $form->call('createSite', $this->siteInput())->assertNotFound();

        Http::assertNothingSent();
        $this->assertDatabaseCount('sites', 0);
    }

    public function test_disabling_local_creation_preserves_existing_sites_and_hides_create_controls(): void
    {
        config(['aeris.organizations_enabled' => true]);
        PortalSetting::current()->fill(['local_site_creation_enabled' => false])->saveOrFail();
        $workerSite = array_replace($this->workerSite(), ['status' => 'ready', 'error' => null]);
        $site = Site::create(['slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id'),
            'port' => 8082, 'url' => 'http://localhost:8082', 'status' => 'ready']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$workerSite])]);

        $this->get('/sites')->assertOk()->assertSee('Local site creation is disabled')
            ->assertDontSee('href="'.route('sites.create').'"', false)
            ->assertSee('href="'.route('sites.local').'"', false);
        $this->get('/sites/'.Site::firstOrFail()->id)->assertOk()
            ->assertSee('Stop containers')->assertSee('Open site');
        $this->assertDatabaseHas('sites', ['slug' => 'example']);
    }

    public function test_creation_without_a_port_records_the_workers_selected_free_port(): void
    {
        $input = $this->siteInput();
        unset($input['port']);
        $allocated = array_replace($this->workerSite(), ['port' => 45678, 'url' => 'http://localhost:45678']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response($allocated, 202)]);

        $this->post('/sites', $input)->assertRedirect('/')->assertSessionHasNoErrors();

        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['auto_port'] === true && $request['port'] === 0);
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'port' => 45678, 'url' => 'http://localhost:45678']);
    }

    public function test_livewire_defaults_to_automatic_ports_and_ignores_inactive_custom_values(): void
    {
        $allocated = array_replace($this->workerSite(), ['port' => 45678, 'url' => 'http://localhost:45678']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response($allocated, 202)]);

        Livewire::test(CreateLocalSiteForm::class)->assertSee('Use custom port')->assertSee('customPort: false', false)
            ->assertSee(':disabled="!customPort"', false)
            ->call('createSite', array_replace($this->siteInput(), ['auto_port' => '1', 'port' => 'not-a-port']))
            ->assertHasNoErrors()->assertRedirect('/');

        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['auto_port'] === true && $request['port'] === 0);
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'port' => 45678]);
    }

    public function test_custom_port_requires_a_valid_number_and_preserves_the_override_after_validation(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response($this->workerSite(), 202)]);
        foreach (['', 1023, 65536, 'not-a-port'] as $port) {
            $this->from('/sites/create')->post('/sites', array_replace($this->siteInput(), [
                'auto_port' => '0', 'port' => $port,
            ]))->assertRedirect('/sites/create')->assertSessionHasErrors('port');
        }
        Http::assertNothingSent();
        $this->get('/sites/create')->assertOk()->assertSee('customPort: true', false);

        $this->post('/sites', $this->siteInput() + ['auto_port' => '0'])
            ->assertRedirect('/')->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['auto_port'] === false && $request['port'] === 8082);
    }

    public function test_automatic_port_creation_rejects_an_inconsistent_worker_url(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response(array_replace($this->workerSite(), ['port' => 45678]), 202)]);
        $input = $this->siteInput();
        unset($input['port']);

        $this->post('/sites', $input)->assertSessionHasErrors('worker');
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'worker_claim_confirmed' => false, 'status' => 'failed']);
    }

    public function test_livewire_site_creation_keeps_credentials_out_of_the_response_and_starts_provisioning(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => function () {
            $other = Cache::lock('cloudflare-integration-settings', 10);
            $acquired = $other->get();
            if ($acquired) {
                $other->release();
            }
            $this->assertFalse($acquired);

            return Http::response($this->workerSite(), 202);
        }]);
        $page = $this->get('/sites/create')->assertOk()->assertSee('wire:loading', false);
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches);
        $response = $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5),
                'updates' => [],
                'calls' => [['path' => '', 'method' => 'createSite', 'params' => [$this->siteInput() + [
                    'theme_source' => 'composer', 'theme_repository' => '', 'theme_ref' => '',
                ]]]],
            ]],
        ]);
        $response->assertOk()->assertDontSee('example-password')->assertSee('/');
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => 'provisioning']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['admin_password'] === 'example-password');
    }

    /**
     * Leave unrelated Livewire component updates independent of Cloudflare settings.
     *
     * @return void
     */
    public function test_unrelated_livewire_update_does_not_acquire_cloudflare_settings_lock(): void
    {
        $page = $this->get('/sites')->assertOk();
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches);
        Cache::partialMock()->shouldReceive('lock')->never();
        $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5),
                'updates' => [],
                'calls' => [],
            ]],
        ])->assertOk();
    }

    /**
     * A forged component name cannot bypass creation locking and provision a site.
     *
     * @return void
     */
    public function test_forged_livewire_component_name_cannot_bypass_creation_lock(): void
    {
        $page = $this->get('/sites/create')->assertOk();
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches);
        $snapshot = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
        $snapshot['memo']['name'] = 'site-list';
        Http::fake();

        $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'updates' => [],
                'calls' => [['path' => '', 'method' => 'createSite', 'params' => [$this->siteInput()]]],
            ]],
        ])->assertStatus(419);
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_livewire_site_creation_reports_failures_without_retaining_credentials(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([], 409)]);
        $component = Livewire::test(CreateLocalSiteForm::class)
            ->call('createSite', $this->siteInput() + [
                'theme_source' => 'git', 'theme_repository' => 'https://github.com/example/theme.git',
            ])->assertHasErrors('worker')->assertDontSee('example-password');
        $this->assertStringNotContainsString('example-password', json_encode($component->snapshot));
        $this->assertStringNotContainsString('https://github.com/example/theme.git', json_encode($component->snapshot));
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'theme', 'worker_claim_confirmed' => false, 'status' => 'failed']);
    }

    public function test_local_creation_accepts_empty_optional_form_fields(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response($this->workerSite(), 202)]);

        app(CreateLocalSite::class)->create($this->siteInput() + [
            'theme_source' => 'composer', 'theme_repository' => '', 'theme_ref' => '',
        ], app(LocalSiteRegistry::class));

        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id')]);
    }

    public function test_site_creation_restores_git_selection_after_a_form_validation_failure(): void
    {
        $this->from('/sites/create')->post('/sites', ['theme_source' => 'git'])
            ->assertRedirect('/sites/create')->assertSessionHasErrors();

        $this->get('/sites/create')->assertOk()
            ->assertSee("themeSource: 'git'", false)
            ->assertSee('<option value="git" selected>', false);
    }

    public function test_local_site_creation_returns_to_local_sites_when_organization_dashboard_is_enabled(): void
    {
        config(['aeris.organizations_enabled' => true]);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response($this->workerSite(), 202)]);

        $this->get('/sites/create')->assertOk()->assertSee(route('sites.local'));
        $this->post('/sites', $this->siteInput())->assertRedirect('/sites');
        $this->assertDatabaseHas('sites', ['slug' => 'example', 'organization_id' => null]);
    }

    public function test_creation_can_send_a_git_repository_and_branch_to_the_worker(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response(array_replace($this->workerSite(), ['slug' => 'theme']), 202)]);
        $this->post('/sites', $this->siteInput() + [
            'theme_source' => 'git', 'theme_repository' => 'https://github.com/example/Theme.git', 'theme_ref' => 'feature/example',
        ])->assertRedirect('/');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['theme_source'] === 'git'
            && $request['theme_repository'] === 'https://github.com/example/Theme.git'
            && $request['slug'] === 'theme'
            && $request['theme_ref'] === 'feature/example');
        $this->assertDatabaseHas('sites', ['slug' => 'theme']);
    }

    public function test_git_theme_slug_is_derived_without_a_submitted_slug_and_invalid_names_are_rejected(): void
    {
        $input = $this->siteInput();
        unset($input['slug']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response(array_replace($this->workerSite(), ['slug' => 'my-theme']), 202)]);
        $this->post('/sites', $input + [
            'theme_source' => 'git', 'theme_repository' => 'https://github.com/example/my-theme',
        ])->assertRedirect('/');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['slug'] === 'my-theme');
        Http::fake();
        foreach (['bad.name.git', '.git', str_repeat('a', 42).'.git'] as $name) {
            $this->post('/sites', $input + [
                'theme_source' => 'git', 'theme_repository' => 'https://github.com/example/'.$name,
            ])->assertSessionHasErrors('theme_repository');
        }
        Http::assertNothingSent();
    }

    public function test_livewire_git_creation_uses_repository_name_for_theme_slug(): void
    {
        $input = $this->siteInput();
        unset($input['slug']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response(array_replace($this->workerSite(), ['slug' => 'my-theme']), 202)]);
        $this->get('/sites/create')->assertOk()->assertSee('Theme slug')
            ->assertSee(':disabled="themeSource === \'git\'"', false);
        Livewire::test(CreateLocalSiteForm::class)->call('createSite', $input + [
            'theme_source' => 'git', 'theme_repository' => 'https://github.com/example/my-theme.git',
        ])->assertHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['slug'] === 'my-theme');
        $this->assertDatabaseHas('sites', ['slug' => 'my-theme']);
    }

    public function test_git_source_rejects_credentials_and_does_not_flash_repository_urls(): void
    {
        Http::fake();
        foreach ([
            'https://secret@github.com/example/theme.git',
            'https://github.com/example/theme.git?token=secret',
            'http://github.com/example/theme.git',
            'https://github.com:443/example/theme.git',
        ] as $repository) {
            $this->post('/sites', $this->siteInput() + [
                'theme_source' => 'git', 'theme_repository' => $repository,
            ])->assertSessionHasErrors('theme_repository');
            $this->assertNull(session('_old_input.theme_repository'));
        }
        Http::assertNothingSent();
    }

    public function test_git_fields_are_required_and_validated_together(): void
    {
        Http::fake();
        $this->post('/sites', $this->siteInput() + ['theme_source' => 'git'])
            ->assertSessionHasErrors('theme_repository');
        $this->post('/sites', $this->siteInput() + [
            'theme_source' => 'git', 'theme_repository' => 'https://github.com/example/theme.git', 'theme_ref' => 'bad..ref',
        ])->assertSessionHasErrors('theme_ref');
        $this->post('/sites', $this->siteInput() + [
            'theme_source' => 'composer', 'theme_repository' => 'https://github.com/example/theme.git',
        ])->assertSessionHasErrors('theme_repository');
        Http::assertNothingSent();
    }

    public function test_worker_failures_do_not_flash_passwords_and_preserve_reservation(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([], 409)]);

        $response = $this->post('/sites', $this->siteInput());

        $response->assertSessionHasErrors('worker');
        $this->assertNull(session('_old_input.password'));
        $this->assertNull(session('_old_input.password_confirmation'));
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'worker_claim_confirmed' => false, 'status' => 'failed']);
    }

    public function test_index_does_not_import_sites_created_by_the_cli(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite('ready')])]);

        $response = $this->get('/');
        $response->assertOk()->assertDontSee('Example')->assertDontSee('Open site')
            ->assertSee('<table class="data-table">', false)->assertSee('Search sites')
            ->assertDontSee('name="action"', false);
        $this->assertDatabaseMissing('sites', ['slug' => 'example']);
        Http::assertNothingSent();
    }

    public function test_no_worker_disables_creation_and_never_uses_environment_defaults(): void
    {
        $input = $this->siteInput();
        unset($input['worker_connection_id']);
        WorkerConnection::query()->delete();
        Http::fake();

        $this->get('/')->assertOk()->assertSee('before creating a site')->assertDontSee('Create a site');
        $this->get('/sites/create')->assertOk()->assertSee('before creating a site')->assertDontSee('name="worker_connection_id"', false);
        $this->post('/sites', $input)->assertSessionHasErrors('worker_connection_id');
        Livewire::test(CreateLocalSiteForm::class)->call('createSite', $input)->assertHasErrors('worker_connection_id');
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    public function test_local_browser_actions_require_opt_in_and_safe_confirmed_state(): void
    {
        config(['aeris.access_mode' => 'hosted', 'aeris.allow_local_site_links' => false,
            'app.url' => 'https://portal.example.test', 'app.debug' => false, 'session.secure' => true, 'session.http_only' => true]);
        $site = $this->registeredSite($this->workerSite('ready'));
        $environment = $site->developmentEnvironment;
        $url = "https://portal.example.test/sites/{$site->id}";
        $this->get($url)->assertOk()->assertDontSee('href="http://localhost:8082', false);
        config(['aeris.allow_local_site_links' => true]);
        $this->get($url)->assertOk()->assertSee('href="http://localhost:8082"', false)
            ->assertSee('href="http://localhost:8082/wp-admin/"', false)->assertSee('only on the computer running the site');
        foreach ([
            ['status' => 'stopped'],
            ['worker_claim_confirmed' => false],
            ['worker_action_pending' => 'stop'],
            ['worker_deletion_pending' => true],
            ['url' => 'http://localhost:9999'],
        ] as $unsafe) {
            $environment->update(array_replace(['status' => 'ready', 'worker_claim_confirmed' => true,
                'worker_action_pending' => null, 'worker_deletion_pending' => false, 'url' => 'http://localhost:8082'], $unsafe));
            $this->get($url)->assertOk()->assertDontSee('href="http://localhost:', false);
        }
    }

    public function test_local_site_record_shows_reservations_but_never_organization_sites(): void
    {
        $local = Site::create(['title' => 'Unconfirmed site', 'slug' => 'unconfirmed']);
        $local->environments()->create(['name' => 'development', 'status' => 'failed', 'worker_claim_confirmed' => false]);
        $organization = Organization::create(['name' => 'Organization', 'slug' => 'org']);
        $private = $organization->sites()->create(['title' => 'Private site', 'slug' => 'private']);

        $this->get("/sites/{$local->id}")->assertOk()
            ->assertSee('Unconfirmed site')->assertSee('Development was not confirmed on its worker')->assertSee('aria-label="Release reservation"', false);
        $this->get("/sites/{$private->id}")->assertNotFound();
    }

    public function test_hosted_site_actions_do_not_offer_worker_local_browser_links(): void
    {
        config([
            'aeris.access_mode' => 'hosted',
            'app.url' => 'https://portal.example.test',
            'app.debug' => false,
            'session.secure' => true,
            'session.http_only' => true,
            'services.aeris_worker.url' => 'https://worker.example.test',
            'aeris.allow_local_site_links' => false,
        ]);
        $site = $this->registeredSite($this->workerSite('ready'));
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite('ready')])]);

        $this->get('https://portal.example.test/')->assertOk()
            ->assertDontSee('href="http://localhost:8082', false)
            ->assertDontSee('aria-label="Open site: Example"', false)
            ->assertDontSee('name="action"', false);
        $this->get("https://portal.example.test/sites/{$site->id}")->assertOk()
            ->assertSee('public routing is not configured')
            ->assertDontSee('href="http://localhost:8082', false)
            ->assertDontSee('aria-label="WordPress admin: Example"', false)
            ->assertSee('Stop containers');
    }

    public function test_hosted_public_urls_have_site_and_admin_links_only_on_environment_cards(): void
    {
        config([
            'aeris.access_mode' => 'hosted',
            'app.url' => 'https://portal.example.test',
            'app.debug' => false,
            'session.secure' => true,
            'session.http_only' => true,
            'services.aeris_worker.url' => 'https://worker.example.test',
        ]);
        $public = array_replace($this->workerSite('ready'), ['url' => 'https://site.example.test']);
        $site = $this->registeredSite($public);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$public])]);
        $this->get('https://portal.example.test/')->assertOk()->assertDontSee('Open site')
            ->assertDontSee('href="https://site.example.test"', false)
            ->assertDontSee('href="https://site.example.test/wp-admin/"', false)->assertSee('>running</span>', false);
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'url' => 'https://site.example.test']);
        $this->get("https://portal.example.test/sites/{$site->id}")->assertOk()
            ->assertSee('href="https://site.example.test"', false)
            ->assertSee('href="https://site.example.test/wp-admin/"', false)->assertSee('>running</span>', false);
    }

    public function test_local_creation_rejects_an_unexpected_public_url(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response(array_replace($this->workerSite(), ['url' => 'https://site.example.test']), 202)]);
        $this->post('/sites', $this->siteInput())->assertSessionHasErrors('worker');
        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'worker_claim_confirmed' => false, 'status' => 'failed']);
    }

    public function test_local_worker_cannot_overwrite_an_organization_site(): void
    {
        $organization = Organization::create(['name' => 'Example organization', 'slug' => 'example-org']);
        $organization->sites()->create(['slug' => 'example', 'title' => 'Organization site']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite('ready')])]);

        $this->get('/')->assertOk()->assertDontSee('Organization site');
        $this->assertDatabaseHas('sites', ['slug' => 'example', 'title' => 'Organization site', 'organization_id' => $organization->id]);
        $this->assertDatabaseCount('site_environments', 0);

        Http::fake();
        $this->post('/sites', $this->siteInput())->assertSessionHasErrors('slug');
        Http::assertNothingSent();
    }

    public function test_portal_rejects_non_local_clients_and_hosts(): void
    {
        Http::fake();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('http://attacker.example/')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_livewire_updates_preserve_the_local_only_boundary(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite('provisioning')])]);
        $page = $this->get('/')->assertOk();
        $this->assertMatchesRegularExpression('/wire:snapshot="([^"]+)"/', $page->getContent());
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshot = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
        $payload = ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]],
        ]]];

        $this->withHeader('X-Livewire', 'true')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->postJson(route('livewire.update'), $payload)->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->postJson(route('livewire.update'), $payload)->assertForbidden();
        $this->postJson(route('default-livewire.update'), $payload)->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->post('/logout')->assertRedirect();
        $this->postJson(route('livewire.update'), $payload)->assertUnauthorized();
    }

    public function test_livewire_refresh_updates_the_development_environment_status(): void
    {
        $this->registeredSite($this->workerSite('provisioning'));
        Http::fakeSequence()
            ->push([$this->workerSite('provisioning')])
            ->push([$this->workerSite('ready')]);

        Livewire::test(SiteList::class)
            ->assertSee('provisioning')
            ->call('$refresh')
            ->assertSee('>running</span>', false);

        $this->assertDatabaseHas('site_environments', ['worker_site_slug' => 'example', 'status' => 'ready']);
    }

    public function test_saved_worker_creation_and_refresh_do_not_expose_host_local_links(): void
    {
        config(['aeris.allow_local_site_links' => false]);
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('b', 32)]);
        Http::fake([
            'remote.example/v1/sites' => fn ($request) => $request->method() === 'POST'
                ? Http::response($this->workerSite(), 202) : Http::response([$this->workerSite('ready')]),
            '127.0.0.1:8081/v1/sites' => Http::response([]),
        ]);
        $this->post('/sites', array_replace($this->siteInput(), ['worker_connection_id' => $worker->id]))->assertRedirect('/');
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true]);
        $this->get('/')->assertOk()->assertSee('Remote')->assertDontSee('Open site');
        $site = Site::where('slug', 'example')->firstOrFail();
        $this->get("/sites/{$site->id}")->assertOk()->assertSee('public routing is not configured')->assertDontSee('>Open site</a>', false);
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $worker->id, 'status' => 'ready']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://remote.example/v1/sites'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('b', 32)));
    }

    public function test_uncertain_remote_creation_is_never_adopted_or_operated_by_slug(): void
    {
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('b', 32)]);
        Http::fake(fn ($request) => str_ends_with($request->url(), '/v1/worker') ? null : throw new ConnectionException('timeout'));
        $this->post('/sites', array_replace($this->siteInput(), ['worker_connection_id' => $worker->id]))->assertSessionHasErrors('worker');
        $site = Site::where('slug', 'example')->firstOrFail();
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $worker->id, 'worker_claim_confirmed' => false, 'status' => 'failed']);
        $this->assertNull(session('_old_input.password'));

        Http::fake([
            'remote.example/v1/sites' => Http::response([$this->workerSite('ready')]),
            '127.0.0.1:8081/v1/sites' => Http::response([]),
        ]);
        $this->get('/')->assertOk()->assertSee('Site creation has not been confirmed')->assertDontSee('Permanently delete site');
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $worker->id, 'worker_claim_confirmed' => false, 'status' => 'failed']);
        Http::fake();
        $this->post("/sites/{$site->id}/lifecycle", ['action' => 'stop'])->assertNotFound();
        $this->withSession(['auth.password_confirmed_at' => time()])->delete("/sites/{$site->id}", ['confirmation' => 'example'])->assertNotFound();
        $this->post("/sites/{$site->id}/release-reservation", ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->post("/sites/{$site->id}/release-reservation", ['confirmation' => 'example'])->assertRedirect('/');
        $this->assertDatabaseMissing('sites', ['slug' => 'example']);
        Http::assertNothingSent();
    }

    public function test_worker_failures_and_colliding_slugs_do_not_overwrite_other_workers(): void
    {
        $first = WorkerConnection::create(['name' => 'First', 'url' => 'https://first.example', 'token' => str_repeat('b', 32)]);
        $second = WorkerConnection::create(['name' => 'Second', 'url' => 'https://second.example', 'token' => str_repeat('c', 32)]);
        $site = Site::create(['slug' => 'example', 'title' => 'First site']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $first->id, 'status' => 'ready']);
        $other = Site::create(['slug' => 'other', 'title' => 'Second site']);
        $other->environments()->create(['name' => 'development', 'worker_site_slug' => 'other', 'worker_connection_id' => $second->id, 'status' => 'ready']);
        $phase = 1;
        Http::fake(function ($request) use (&$phase) {
            if (str_contains($request->url(), '127.0.0.1')) {
                return Http::response($phase === 1 ? [$this->workerSite('ready')] : []);
            }
            if ($phase === 1) {
                return str_contains($request->url(), 'first.example') ? Http::response([]) : Http::response([], 500);
            }

            return Http::response([$this->workerSite('ready')]);
        });
        $this->get('/')->assertOk()->assertSee('Second:');
        $this->assertDatabaseHas('sites', ['slug' => 'example', 'title' => 'First site']);
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $first->id, 'status' => 'missing']);
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $second->id, 'status' => 'ready']);
        $phase = 2;
        $this->get('/')->assertOk();
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $first->id, 'status' => 'ready']);
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $second->id, 'status' => 'missing']);
        $this->assertDatabaseHas('sites', ['slug' => 'example', 'title' => 'Example']);
        Http::fake();
        $this->post('/sites', array_replace($this->siteInput(), ['worker_connection_id' => $second->id]))->assertSessionHasErrors('slug');
        Http::assertNothingSent();
    }

    public function test_a_stale_creation_response_cannot_confirm_a_replacement_reservation(): void
    {
        $worker = WorkerConnection::create(['name' => 'Remote', 'url' => 'https://remote.example', 'token' => str_repeat('b', 32)]);
        $site = Site::create(['slug' => 'example', 'title' => 'Replacement']);
        $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id,
            'worker_claim_confirmed' => false, 'status' => 'provisioning',
        ]);
        try {
            app(LocalSiteRegistry::class)->sync($this->workerSite(), $worker->id, $site->id + 1);
            $this->fail('A stale response must not confirm a different reservation.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('original worker reservation', $exception->getMessage());
        }
        $this->assertDatabaseHas('sites', ['slug' => 'example', 'title' => 'Replacement']);
        $this->assertDatabaseHas('site_environments', ['worker_connection_id' => $worker->id, 'worker_claim_confirmed' => false]);
    }

    /**
     * Create a confirmed worker placement for refresh tests.
     *
     * @param  array<string, mixed>  $data
     * @return Site
     */
    private function registeredSite(array $data): Site
    {
        $site = Site::create(['slug' => $data['slug'], 'title' => $data['title']]);
        $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => $data['slug'],
            'worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id'),
            'worker_claim_confirmed' => true, 'port' => $data['port'], 'url' => $data['url'], 'status' => $data['status'],
        ]);

        return $site;
    }

    private function siteInput(): array
    {
        return [
            'slug' => 'example',
            'title' => 'Example',
            'port' => 8082,
            'admin_user' => 'admin',
            'admin_email' => 'admin@example.test',
            'password' => 'example-password',
            'password_confirmation' => 'example-password', 'resource_disk_mb' => 0,
            'worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id'),
        ];
    }

    private function workerSite(string $status = 'provisioning'): array
    {
        return [
            'slug' => 'example',
            'title' => 'Example',
            'port' => 8082,
            'url' => 'http://localhost:8082',
            'status' => $status,
            'resources' => ResourceAllocations::defaults('development'),
            'reserve_all_environments' => false,
            'resource_plan' => ResourcePlans::fromAllocation(ResourceAllocations::defaults('development'), 'development'),
        ];
    }
}
