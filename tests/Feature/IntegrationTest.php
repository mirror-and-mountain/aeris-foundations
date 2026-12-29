<?php

namespace Tests\Feature;

use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEmail;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareSmtpCheck;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareZones;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\PortalMail;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class IntegrationTest extends TestCase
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
        ]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Http::preventStrayRequests();
    }

    /**
     * Lock Cloudflare settings before the operator row for every settings mutation.
     *
     * @return void
     */
    public function test_cloudflare_settings_lock_precedes_operator_authorization(): void
    {
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('a', 32)]);
        $checks = 0;
        DB::listen(function ($query) use (&$checks): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '"users"')) {
                $other = Cache::lock('cloudflare-integration-settings', 10);
                $acquired = $other->get();
                if ($acquired) {
                    $other->release();
                }
                $this->assertFalse($acquired);
                $checks++;
            }
        });
        foreach ([
            ['PUT', '/integrations/cloudflare'],
            ['POST', '/integrations/cloudflare/connection'],
            ['DELETE', '/integrations/cloudflare/connection'],
            ['PUT', "/integrations/cloudflare/workers/{$worker->id}"],
        ] as [$method, $url]) {
            $before = $checks;
            $this->json($method, $url, [])->assertUnprocessable();
            $this->assertGreaterThan($before, $checks);
        }
    }

    /**
     * Report a busy settings lock against the field appropriate to each route.
     *
     * @return void
     */
    public function test_cloudflare_settings_lock_contention_uses_route_specific_errors(): void
    {
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('a', 32)]);
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('block')->with(5)->times(4)->andThrow(new LockTimeoutException);
        $repository = Cache::store();
        $original = $repository->getStore();
        $store = Mockery::mock($original)->makePartial();
        $store->shouldReceive('lock')->with('cloudflare-integration-settings', 900)->times(4)->andReturn($lock);
        $repository->setStore($store);
        try {
            foreach ([
                ['PUT', '/integrations/cloudflare', 'integration', 'messages.integrations.management.another-administrator-is-updating-cloudflare-please-refresh'],
                ['POST', '/integrations/cloudflare/connection', 'connection', 'messages.integrations.management.cloudflare-settings-are-being-updated-refresh-this'],
                ['DELETE', '/integrations/cloudflare/connection', 'connection', 'messages.integrations.management.cloudflare-settings-are-being-updated-refresh-this'],
                ['PUT', "/integrations/cloudflare/workers/{$worker->id}", 'worker', 'pages.workers.routing.errors.settings-busy'],
            ] as [$method, $url, $field, $copy]) {
                $this->json($method, $url, [])->assertUnprocessable()->assertJsonValidationErrors($field)
                    ->assertJsonPath("errors.$field.0", Copy::text($copy));
            }
        } finally {
            $repository->setStore($original);
        }
    }

    public function test_credentials_are_encrypted_write_only_and_not_flashed_on_validation_failure(): void
    {
        Http::fake(fn ($request) => Http::response(['success' => true, 'result' => str_ends_with($request->url(), '/r2/buckets') ? ['buckets' => []] : []]));
        $data = ['token' => str_repeat('secret', 8), 'account_id' => str_repeat('a', 32)];
        $test = $this->postJson('/integrations/cloudflare/connection/test', $data)->assertOk()->assertJsonPath('verified', true);
        $this->assertDatabaseCount('integrations', 0);
        $this->from('/integrations/cloudflare')->post('/integrations/cloudflare/connection', $data + ['verification' => $test->json('verification')])
            ->assertRedirect('/integrations/cloudflare')->assertSessionHasNoErrors();
        $record = Integration::firstOrFail();
        $this->assertSame($data['token'], $record->credentials['token']);
        $raw = DB::connection()->table('integrations')->value('credentials');
        $this->assertStringNotContainsString($data['token'], $raw);
        $this->get('/integrations/cloudflare')->assertOk()->assertDontSee($data['token']);
        $this->put('/integrations/cloudflare', ['enabled' => '0'])
            ->assertSessionHasErrors('enabled');
        $this->assertSame($data['token'], $record->fresh()->credentials['token']);
        $this->put('/integrations/cloudflare', $data + ['zone_id' => 'invalid'])
            ->assertSessionHasErrors('zone_id');
        $this->assertNull(session('_old_input.token'));
        $this->put('/integrations/cloudflare', ['token' => 'different-token'])->assertSessionHasErrors('token');
        Http::assertSentCount(2);
    }

    /**
     * Record the email check on the Cloudflare page and advertise the sender only while it passes.
     *
     * @return void
     */
    public function test_cloudflare_email_check_controls_mail_sender_availability(): void
    {
        $integration = $this->connectedAccount();
        $page = $this->get('/integrations/cloudflare')->assertOk()->assertSee('Email Sending: Edit')
            ->assertSee(Copy::text('pages.integrations.cloudflare.email-status-unchecked'))
            ->assertSee(route('settings.mail'), false)->assertDontSee('read-token')
            ->assertSee('data-guide-title="Email sending"', false);
        $this->assertMatchesRegularExpression(
            '/<template id="aeris-guide-[^"]+"><p>A connected account is offered as a sender in Settings &gt; Mail\..*?<\/p>\s*<\/template>/s',
            $page->getContent(),
        );
        $this->get('/integrations')->assertOk()->assertSee('Mailing: Available');

        $email = Mockery::mock(CloudflareEmail::class)->makePartial();
        $email->shouldReceive('verify')->once()->andThrow(new TransportException('Authentication failed.'));
        $this->app->instance(CloudflareEmail::class, $email);
        $this->post('/integrations/cloudflare/email/check')->assertSessionHasErrors('cloudflare_email');
        $this->assertFalse($integration->fresh()->settings['email_available']);
        $this->get('/integrations')->assertOk()->assertSee('Mailing: Not available');
        $this->assertArrayNotHasKey('cloudflare', app(PortalMail::class)->senders());

        $email = Mockery::mock(CloudflareEmail::class)->makePartial();
        $email->shouldReceive('verify')->once()->andReturnNull();
        $this->app->instance(CloudflareEmail::class, $email);
        $this->post('/integrations/cloudflare/email/check')->assertSessionHasNoErrors();
        $this->assertTrue($integration->fresh()->settings['email_available']);
        $this->assertFalse($integration->fresh()->settings['domains_enabled']);
        $this->assertFalse($integration->fresh()->settings['storage_enabled']);
        $this->assertArrayHasKey('cloudflare', app(PortalMail::class)->senders());
        Http::assertNothingSent();
    }

    /**
     * Select Cloudflare per audience on the Mail tab only after a live check, with customer mail feature-gated.
     *
     * @return void
     */
    public function test_mail_settings_verify_cloudflare_per_audience(): void
    {
        $integration = $this->connectedAccount();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris']);
        $this->get('/settings/mail')->assertOk()->assertSee('Cloudflare Email Service')
            ->assertSee('id="email-alerts"', false)->assertDontSee('name="audience" value="customer"', false);
        $this->put('/settings/mail', ['audience' => 'customer', 'mailer' => 'cloudflare'])->assertSessionHasErrors('audience');

        $email = Mockery::mock(CloudflareEmail::class)->makePartial();
        $email->shouldReceive('verify')->once()->andThrow(new TransportException('Authentication failed.'));
        $this->app->instance(CloudflareEmail::class, $email);
        $data = ['audience' => 'operator', 'mailer' => 'cloudflare', 'from' => 'alerts@example.test', 'from_name' => 'Ops'];
        $this->put('/settings/mail', $data)->assertSessionHasErrors('mailer');
        $this->assertNull(PortalSetting::current()->operator_mailer);

        $email = Mockery::mock(CloudflareEmail::class)->makePartial();
        $email->shouldReceive('verify')->once()->andReturnNull();
        $this->app->instance(CloudflareEmail::class, $email);
        $integration->forceFill(['settings' => array_replace($integration->settings, ['email_available' => null])])->saveOrFail();
        $this->put('/settings/mail', $data)->assertRedirect('/settings/mail')->assertSessionHasNoErrors();
        $settings = PortalSetting::current();
        $this->assertSame('cloudflare', $settings->operator_mailer);
        $this->assertSame('alerts@example.test', $settings->operator_mail_from);
        $this->assertSame('Ops', $settings->operator_mail_from_name);
        $this->assertNull($settings->customer_mailer);

        $settings->forceFill(['customer_portals_enabled' => true])->saveOrFail();
        $this->get('/settings/mail')->assertOk()->assertSee('name="audience" value="customer"', false);
        $integration->forceFill(['settings' => array_replace($integration->fresh()->settings, ['email_available' => false])])->saveOrFail();
        $this->get('/settings/mail')->assertOk()
            ->assertSee(Copy::text('messages.mail.sender-unavailable', ['sender' => 'Cloudflare Email Service']));
    }

    /**
     * Verify the SMTP check requires a successful AUTH exchange and never sends a message.
     *
     * @return void
     */
    public function test_cloudflare_smtp_check_requires_authentication_without_sending(): void
    {
        $stream = new CloudflareSmtpTestStream(["220 ready\r\n", "250-local\r\n", "250 AUTH PLAIN\r\n",
            "235 authenticated\r\n", "221 bye\r\n"]);
        $transport = new CloudflareSmtpCheck('synthetic-token');
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($transport, $stream);
        $transport->start();
        $transport->stop();
        $this->assertCount(3, $stream->commands);
        $this->assertStringStartsWith('AUTH PLAIN ', $stream->commands[1]);
        $this->assertSame("QUIT\r\n", $stream->commands[2]);

        $stream = new CloudflareSmtpTestStream(["220 ready\r\n", "250-local\r\n", "250 OK\r\n", "221 bye\r\n"]);
        $transport = new CloudflareSmtpCheck('synthetic-token');
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($transport, $stream);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('did not confirm SMTP authentication');
        $transport->start();
    }

    /**
     * Reject a token when the SMTP server refuses authentication.
     *
     * @return void
     */
    public function test_cloudflare_smtp_check_rejects_failed_authentication(): void
    {
        $stream = new CloudflareSmtpTestStream(["220 ready\r\n", "250-local\r\n", "250 AUTH PLAIN\r\n",
            "535 authentication failed\r\n", "250 reset\r\n"]);
        $transport = new CloudflareSmtpCheck('synthetic-token');
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($transport, $stream);
        $this->expectException(TransportException::class);
        $transport->start();
    }

    /**
     * Generate single-label vanity hostnames only from the verified zone.
     *
     * @return void
     */
    public function test_site_base_is_derived_from_the_verified_zone(): void
    {
        $this->connectedAccount();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => str_repeat('b', 32), 'account' => ['id' => str_repeat('a', 32)], 'name' => 'example.com',
        ]])]);
        $data = [
            'operation' => 'test',
            'token' => 'read-token', 'account_id' => str_repeat('a', 32),
            'zone_id' => str_repeat('b', 32), 'automatic_domains' => '1',
        ];
        $this->put('/integrations/cloudflare', $data)->assertSessionHasNoErrors();
        $this->assertSame('example.com', Integration::firstOrFail()->settings['base_domain']);
        $data['enabled'] = '1';
        $data['operation'] = 'save';
        $this->put('/integrations/cloudflare', $data)->assertSessionHasNoErrors();
        $record = Integration::firstOrFail();
        $record->update(['settings' => array_replace($record->settings, ['base_domain' => 'sites.example.com'])]);
        WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)])
            ->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        $routing = app(CloudflareRouting::class);
        $this->assertSame('https://theme-dev.example.com', $routing->siteUrl('theme', 'development', 1));
        $this->assertSame('https://theme-stage.example.com', $routing->siteUrl('theme', 'staging', 1));
        $this->assertSame('https://theme.example.com', $routing->siteUrl('theme', 'production', 1));
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertDontSee('name="site_subdomain"', false)->assertDontSee('name="update_site_subdomain"', false);
        Http::assertSentCount(1);
    }

    /**
     * Reject removed hostname overrides and account changes.
     *
     * @return void
     */
    public function test_site_base_rejects_invalid_input_and_a_zone_from_another_account(): void
    {
        $this->connectedAccount();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => str_repeat('b', 32), 'account' => ['id' => str_repeat('a', 32)], 'name' => 'example.com',
        ]])]);
        $data = [
            'operation' => 'test',
            'enabled' => '0', 'token' => 'read-token', 'account_id' => str_repeat('a', 32),
            'zone_id' => str_repeat('b', 32), 'site_subdomain' => 'bad_label', 'automatic_domains' => '1',
        ];
        $this->put('/integrations/cloudflare', $data)->assertSessionHasErrors('site_subdomain');
        $this->put('/integrations/cloudflare', array_replace($data, ['site_subdomain' => 'sites.example.com']))
            ->assertSessionHasErrors('site_subdomain');
        unset($data['site_subdomain']);
        $this->put('/integrations/cloudflare', array_replace($data, ['update_site_subdomain' => '1']))
            ->assertSessionHasErrors('update_site_subdomain');
        $this->put('/integrations/cloudflare', array_replace($data, ['account_id' => str_repeat('c', 32)]))
            ->assertSessionHasErrors('account_id');
        $this->put('/integrations/cloudflare', array_replace($data, ['base_domain' => 'outside.example']))
            ->assertSessionHasErrors('base_domain');
        $this->assertDatabaseCount('integrations', 1);
        Http::assertNothingSent();
    }

    /**
     * Require verification before replacing a legacy base with unknown zone metadata.
     *
     * @return void
     */
    public function test_existing_site_base_survives_unrelated_saves_and_failed_verification(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $settings = $integration->settings + ['base_domain' => 'sites.example.com'];
        unset($settings['zone_name']);
        $integration->update(['settings' => $settings]);
        $data = [
            'enabled' => '1', 'token' => '', 'account_id' => str_repeat('a', 32),
            'zone_id' => str_repeat('b', 32), 'automatic_domains' => '0',
        ];
        $this->put('/integrations/cloudflare', $data)->assertSessionHasErrors('zone_id');
        $this->assertSame('sites.example.com', $integration->fresh()->settings['base_domain']);
        WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)])
            ->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        $this->expectException(CloudflareOperationException::class);
        $this->expectExceptionMessage('Test and save the Cloudflare Zone ID');
        app(CloudflareRouting::class)->siteUrl('theme', 'development', 1);
    }

    /**
     * Preserve legacy settings and credentials when zone verification fails.
     *
     * @return void
     */
    public function test_failed_zone_verification_preserves_the_saved_configuration(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['base_domain' => 'sites.example.com']]);
        $data = ['enabled' => '1', 'zone_id' => str_repeat('b', 32), 'operation' => 'test'];
        Http::assertNothingSent();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false, 'errors' => [['code' => 9109]]], 403)]);
        $credentials = $integration->fresh()->credentials;
        $this->put('/integrations/cloudflare', $data)->assertSessionHasErrors('zone_id');
        $this->assertSame('sites.example.com', $integration->fresh()->settings['base_domain']);
        $this->assertSame($credentials, $integration->fresh()->credentials);
    }

    /**
     * Normalize saved defaults to the zone without rewriting existing site addresses.
     *
     * @return void
     */
    public function test_verified_zone_replaces_the_default_base_without_rewriting_existing_addresses(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + [
            'base_domain' => 'sites.example.com', 'zone_name' => 'example.com',
        ]]);
        $site = Site::create(['application' => 'meros', 'slug' => 'legacy', 'title' => 'Legacy']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'legacy',
            'url' => 'https://dev-legacy.sites.example.com', 'status' => 'ready']);
        $data = [
            'enabled' => '1', 'token' => '', 'account_id' => str_repeat('a', 32),
            'zone_id' => str_repeat('b', 32), 'automatic_domains' => '0',
        ];
        $this->put('/integrations/cloudflare', $data)->assertSessionHasNoErrors();
        $this->assertSame('example.com', $integration->fresh()->settings['base_domain']);
        $this->assertSame('https://dev-legacy.sites.example.com', $environment->fresh()->url);
        Http::assertNothingSent();
    }

    /**
     * Replace the legacy default base after successful zone verification.
     *
     * @return void
     */
    public function test_legacy_site_base_can_be_explicitly_replaced_by_the_verified_zone(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['base_domain' => 'sites.example.com']]);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => str_repeat('b', 32), 'account' => ['id' => str_repeat('a', 32)], 'name' => 'example.com',
        ]])]);
        $this->put('/integrations/cloudflare', [
            'operation' => 'test',
            'enabled' => '1', 'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'automatic_domains' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame('example.com', $integration->fresh()->settings['base_domain']);
        $this->assertSame('example.com', $integration->fresh()->settings['zone_name']);
        Http::assertSentCount(1);
    }

    /**
     * Keep unresolved states visible without exposing manual infrastructure controls.
     *
     * @return void
     */
    public function test_tunnel_screen_explains_automatic_setup_and_unconfirmed_creation(): void
    {
        $this->integration();
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:7', 'account_id' => str_repeat('a', 32),
            'zone_id' => str_repeat('b', 32), 'name' => 'aeris-test', 'state' => 'uncertain',
        ]);
        $deployment->routes()->create([
            'hostname' => 'pending.example.com', 'origin' => 'http://localhost:18082', 'kind' => 'site', 'state' => 'pending',
        ]);
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee('manual tunnel creation is not required')
            ->assertSee('theme-dev.example.com')->assertSee('theme-stage.example.com')->assertSee('theme.example.com')
            ->assertDontSee('dev-theme.sites.example.com')
            ->assertSee('Tunnel creation could not be confirmed. Use Check and fix')->assertSee('pending.example.com')
            ->assertDontSee('Check for created tunnel')
            ->assertDontSee('Advanced tunnel and route controls')
            ->assertSee(route('integrations.cloudflare.tunnels.repair', $deployment), false)
            ->assertSee(Copy::text('pages.integrations.cloudflare.tunnel-fix-help.uncertain'))
            ->assertDontSee('/integrations/cloudflare/routes', false)
            ->assertSee('Customer domains need not be within the selected zone');
        $deployment->update(['state' => 'configured', 'tunnel_id' => '11111111-1111-4111-8111-111111111111']);
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertDontSee('Add portal route')->assertDontSee('Reconcile route')
            ->assertDontSee('Delete route')->assertDontSee('Start / reconcile connector')
            ->assertDontSee('/integrations/cloudflare/tunnels', false)
            ->assertDontSee('/integrations/cloudflare/routes', false);
    }

    public function test_provider_failures_expose_only_safe_diagnostic_codes(): void
    {
        $this->integration();
        Http::fake(['api.cloudflare.com/*' => Http::response([
            'success' => false, 'errors' => [['code' => 10000, 'message' => 'sensitive provider detail']],
        ], 403)]);
        foreach ([
            fn () => app(CloudflareApi::class)->request('POST', '/accounts/test/cfd_tunnel', [], true),
            fn () => app(CloudflareApi::class)->assertR2BucketPrivate(Integration::firstOrFail(), str_repeat('a', 32), 'aeris-backups'),
        ] as $operation) {
            try {
                $operation();
                $this->fail('A failed Cloudflare request was accepted.');
            } catch (CloudflareOperationException $exception) {
                $this->assertStringContainsString('HTTP 403; Cloudflare error codes: 10000', $exception->getMessage());
                $this->assertStringNotContainsString('sensitive provider detail', $exception->getMessage());
            }
        }
    }

    public function test_cloudflare_setup_guide_explains_required_configuration(): void
    {
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee('data-aeris-guide', false)->assertSee('Zone ID')
            ->assertSee('Cloudflare Tunnel')->assertSee('SSL and Certificates')
            ->assertSee('tunnel and DNS write permissions are checked when those operations run')
            ->assertSee('Cloudflare is required for site domains and tunnels');
    }

    /**
     * Keep account-management and S3 credentials out of validation session state.
     *
     * @return void
     */
    public function test_r2_credentials_are_not_flashed_when_configuration_is_invalid(): void
    {
        $this->put('/integrations/cloudflare', [
            'enabled' => '0', 'automatic_domains' => '0', 'storage_enabled' => '1',
            'backup_storage' => 'r2', 'account_id' => 'invalid',
            'r2_access_key_id' => 'private-access-key', 'r2_secret_access_key' => 'private-secret-key',
        ])->assertSessionHasErrors('account_id')
            ->assertSessionMissing('_old_input.r2_access_key_id')
            ->assertSessionMissing('_old_input.r2_secret_access_key');
        $this->assertDatabaseCount('integrations', 0);
        Http::assertNothingSent();
    }

    /**
     * Permit storage-only configuration without requiring or checking a domain zone.
     *
     * @return void
     */
    public function test_r2_only_setup_does_not_enable_domains_or_require_a_zone(): void
    {
        $this->connectedAccount('r2-management-token');
        $this->partialMock(CloudflareR2Storage::class, fn ($mock) => $mock->shouldReceive('testConnection')->once());
        Http::fake(fn ($request) => Http::response(['success' => true, 'result' => match (true) {
            str_ends_with($request->url(), '/managed') => ['enabled' => false],
            str_ends_with($request->url(), '/custom') => ['domains' => []],
            default => ['name' => 'aeris-backups'],
        }]));
        $configuration = [
            'service' => 'storage', 'operation' => 'test',
            'r2_bucket' => 'aeris-backups', 'r2_access_key_id' => 'access-key', 'r2_secret_access_key' => 'secret-key',
        ];
        $this->put('/integrations/cloudflare', $configuration)->assertSessionHasNoErrors();
        $record = Integration::firstOrFail();
        $this->assertFalse($record->enabled);
        $this->assertTrue($record->settings['storage_verified']);
        $this->assertFalse($record->settings['storage_enabled']);
        $this->get('/integrations/cloudflare')->assertSee('Save storage settings');
        $this->put('/integrations/cloudflare', [
            'service' => 'storage', 'storage_enabled' => '1', 'backup_storage' => 'r2', 'r2_bucket' => 'aeris-backups',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Integration::firstOrFail()->enabled);
        $this->assertFalse(app(CloudflareApi::class)->automaticDomains());
        $this->assertFalse(app(CloudflareApi::class)->provisioningEnabled());
        $this->put('/integrations/cloudflare', [
            'service' => 'storage', 'storage_enabled' => '1', 'r2_bucket' => 'changed-bucket',
        ])->assertSessionHasErrors('r2_bucket');
        $this->assertSame('aeris-backups', $record->fresh()->settings['r2_profiles'][$record->fresh()->settings['r2_profile_id']]['bucket']);
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Create a missing bucket with connected credentials during configuration testing.
     *
     * @return void
     */
    public function test_missing_bucket_is_created_during_testing_and_saved_disabled(): void
    {
        $this->connectedAccount();
        $record = Integration::firstOrFail();
        $this->partialMock(CloudflareR2Storage::class, fn ($mock) => $mock->shouldReceive('testConnection')->once());
        Http::fake(function ($request) {
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/aeris-backups')) {
                return Http::response(['success' => false, 'errors' => [['code' => 10006]]], 404);
            }

            return Http::response(['success' => true, 'result' => match (true) {
                $request->method() === 'POST' => ['name' => 'aeris-backups'],
                str_ends_with($request->url(), '/managed') => ['enabled' => false],
                default => ['domains' => []],
            }]);
        });
        $this->put('/integrations/cloudflare', [
            'service' => 'storage', 'operation' => 'test', 'r2_bucket' => 'aeris-backups',
            'r2_access_key_id' => 'access-key', 'r2_secret_access_key' => 'secret-key',
        ])->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->settings['storage_enabled']);
        $this->assertTrue($record->fresh()->settings['storage_verified']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['name'] === 'aeris-backups'
            && $request->hasHeader('Authorization', 'Bearer read-token'));
        Http::assertSentCount(4);
    }

    /**
     * Surface an unconfirmed bucket operation without persisting or hiding it.
     *
     * @return void
     */
    public function test_unconfirmed_bucket_creation_is_reported_as_a_failure(): void
    {
        $this->integration();
        $this->mock(CloudflareR2Storage::class, function ($mock): void {
            $mock->shouldReceive('configure')->once()
                ->andThrow(new CloudflareOperationException('Bucket creation could not be confirmed. Inspect Cloudflare before retrying.'));
        });
        $this->put('/integrations/cloudflare', [
            'service' => 'storage', 'operation' => 'test', 'r2_bucket' => 'aeris-backups',
        ])->assertSessionHasErrors('r2_bucket');
        $this->assertDatabaseCount('integrations', 1);
    }

    /**
     * Prepare a missing bucket before Cloudflare can issue bucket-scoped S3 credentials.
     *
     * @return void
     */
    public function test_new_bucket_can_be_created_before_scoped_keys_without_enabling_storage(): void
    {
        $record = $this->connectedAccount();
        $this->partialMock(CloudflareR2Storage::class, fn ($mock) => $mock->shouldNotReceive('testConnection'));
        Http::fake(function ($request) {
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/new-backups')) {
                return Http::response(['success' => false, 'errors' => [['code' => 10006]]], 404);
            }

            return Http::response(['success' => true, 'result' => match (true) {
                $request->method() === 'POST' => ['name' => 'new-backups'],
                str_ends_with($request->url(), '/managed') => ['enabled' => false],
                default => ['domains' => []],
            }]);
        });
        $this->put('/integrations/cloudflare', [
            'service' => 'storage', 'operation' => 'test', 'r2_bucket' => 'new-backups',
        ])->assertSessionHasErrors(['r2_bucket' => 'The private bucket was created. Create bucket-scoped Object Read & Write credentials in Cloudflare, enter both access keys, then test again. This configuration has not passed storage verification. Configuration was not saved. Any bucket created remains in Cloudflare.']);
        $this->assertFalse($record->fresh()->settings['storage_enabled']);
        $this->assertArrayNotHasKey('storage_verified', $record->fresh()->settings);
        $this->assertArrayNotHasKey('r2_profiles', $record->fresh()->settings);
        Http::assertSentCount(4);
    }

    /**
     * Test only the saved storage configuration and report successful private cleanup.
     *
     * @return void
     */
    public function test_storage_connection_check_uses_saved_integration(): void
    {
        $this->integration();
        $record = Integration::firstOrFail();
        $this->mock(CloudflareR2Storage::class, function ($mock) use ($record): void {
            $mock->shouldReceive('testConnection')->once()
                ->with(Mockery::on(fn ($integration) => $integration->is($record)));
        });
        $this->from('/integrations/cloudflare')
            ->post('/integrations/cloudflare/storage/check')
            ->assertRedirect('/integrations/cloudflare')->assertSessionHasNoErrors();
        Http::assertNothingSent();
    }

    public function test_global_integration_settings_are_not_available_to_scoped_operators(): void
    {
        auth('web')->user()->update(['role' => PortalRole::OrganizationManager]);
        $this->get('/integrations')->assertForbidden();
        $this->put('/integrations/cloudflare', [])->assertForbidden();
        $this->post('/integrations/cloudflare/storage/check')->assertForbidden();
        $this->postJson('/integrations/cloudflare/connection/test', [])->assertForbidden();
        $this->post('/integrations/cloudflare/connection', [])->assertForbidden();
        $this->delete('/integrations/cloudflare/connection', [])->assertForbidden();
        Http::assertNothingSent();
    }

    /**
     * Require successful read-only checks for both services before accepting a connection.
     *
     * @return void
     */
    public function test_connection_failure_reports_each_service_without_saving_or_exposing_credentials(): void
    {
        Http::fake(fn ($request) => str_contains($request->url(), '/cfd_tunnel')
            ? Http::response(['success' => true, 'result' => []])
            : Http::response(['success' => false, 'errors' => [['code' => 10000, 'message' => 'private-provider-message']]], 403));
        $data = ['account_id' => str_repeat('a', 32), 'token' => 'private-api-token'];
        $this->postJson('/integrations/cloudflare/connection/test', $data)
            ->assertOk()->assertJsonPath('verified', false)->assertJsonPath('verification', null)
            ->assertJsonPath('checks.domains.ok', true)->assertJsonPath('checks.storage.ok', false)
            ->assertDontSee('private-api-token')->assertDontSee('private-provider-message')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/integrations/cloudflare/connection', $data + ['verification' => str_repeat('x', 64)])
            ->assertSessionHasErrors('connection')->assertSessionMissing('_old_input.token');
        $this->assertDatabaseCount('integrations', 0);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Bind successful checks to the exact credentials, session and expiry.
     *
     * @return void
     */
    public function test_connection_proof_rejects_changed_expired_or_stale_credentials(): void
    {
        Http::fake(fn ($request) => Http::response(['success' => true,
            'result' => str_contains($request->url(), '/r2/buckets') ? ['buckets' => []] : []]));
        $data = ['account_id' => str_repeat('a', 32), 'token' => 'private-api-token'];
        $test = $this->postJson('/integrations/cloudflare/connection/test', $data)->assertOk();
        $this->assertArrayNotHasKey('token', session('cloudflare.connection_test'));
        $this->post('/integrations/cloudflare/connection', array_replace($data, [
            'token' => 'different-token', 'verification' => $test->json('verification'),
        ]))->assertSessionHasErrors('connection');
        $this->travel(6)->minutes();
        $this->post('/integrations/cloudflare/connection', $data + ['verification' => $test->json('verification')])
            ->assertSessionHasErrors('connection');
        $this->travelBack();
        Integration::create(['provider' => 'cloudflare', 'enabled' => false,
            'credentials' => [], 'settings' => ['connected' => false, 'connection_revision' => 'changed']]);
        $this->post('/integrations/cloudflare/connection', $data + ['verification' => $test->json('verification')])
            ->assertSessionHasErrors('connection');
        $this->assertFalse(Integration::firstOrFail()->connected());
        $this->assertSame([], Integration::firstOrFail()->credentials);
    }

    /**
     * Prevent forged service requests and bucket creation before connecting.
     *
     * @return void
     */
    public function test_services_are_read_only_and_server_gated_until_account_connection(): void
    {
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee('Connect your Cloudflare account above before configuring services.')
            ->assertDontSee('id="enabled"', false)->assertDontSee('name="automatic_domains"', false);
        $this->put('/integrations/cloudflare', ['storage_enabled' => '1'])->assertSessionHasErrors('connection');
        $this->assertDatabaseCount('integrations', 0);
        Http::assertNothingSent();
    }

    /**
     * Verify the zone before enabling the required service in a single step.
     *
     * @return void
     */
    public function test_zone_test_enables_automatic_domains_only_after_successful_verification(): void
    {
        $record = $this->connectedAccount();
        $zone = str_repeat('b', 32);
        $this->get('/integrations/cloudflare')->assertDontSee('id="enabled"', false);
        $this->put('/integrations/cloudflare', ['enabled' => '1', 'zone_id' => $zone])
            ->assertSessionHasErrors('enabled');
        Http::assertNothingSent();
        Http::fake(['api.cloudflare.com/*' => Http::sequence()
            ->push(['success' => true, 'result' => ['id' => $zone, 'account' => ['id' => str_repeat('c', 32)], 'name' => 'example.com']])
            ->push(['success' => true, 'result' => ['id' => $zone, 'account' => ['id' => str_repeat('a', 32)], 'name' => 'example.com']])]);
        $this->put('/integrations/cloudflare', ['zone_id' => $zone, 'operation' => 'test'])->assertSessionHasErrors('zone_id');
        $this->assertArrayNotHasKey('zone_id', $record->fresh()->settings);
        $this->put('/integrations/cloudflare', ['zone_id' => $zone, 'operation' => 'test'])->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->settings['zone_verified']);
        $this->assertTrue($record->fresh()->settings['domains_enabled']);
        $this->get('/integrations/cloudflare')->assertDontSee('id="enabled"', false);
        $this->assertTrue(app(CloudflareApi::class)->automaticDomains());
        $this->assertTrue($record->fresh()->settings['automatic_domains']);
        Http::assertSentCount(2);
    }

    /**
     * Keep vanity-address users protected even when a legacy route has no inventory row.
     *
     * @return void
     */
    public function test_vanity_addresses_prevent_disabling_domains_or_disconnecting(): void
    {
        $this->integration();
        $record = Integration::firstOrFail();
        $record->update(['settings' => $record->settings + ['base_domain' => 'example.com']]);
        $site = Site::create(['application' => 'meros', 'slug' => 'theme', 'title' => 'Theme', 'source' => 'composer']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'theme', 'status' => 'ready',
            'url' => 'https://dev-theme.example.com']);
        $this->put('/integrations/cloudflare', ['enabled' => '0'])->assertSessionHasErrors('enabled');
        $this->put('/integrations/cloudflare', ['enabled' => '1', 'zone_id' => str_repeat('b', 32),
            'site_subdomain' => 'replacement', 'update_site_subdomain' => '1'])->assertSessionHasErrors('site_subdomain');
        $this->delete('/integrations/cloudflare/connection', ['confirmed' => '1'])->assertSessionHasErrors('connection');
        $this->assertTrue($record->fresh()->enabled);
        $this->assertTrue($record->fresh()->connected());
        Http::assertNothingSent();
    }

    /**
     * Reject zone replacements for every managed dependency, even with no tunnel inventory.
     *
     * @param  string  $dependency  The existing public-address dependency.
     * @return void
     */
    #[DataProvider('zoneDependencies')]
    public function test_zone_changes_are_locked_while_dependencies_remain(string $dependency): void
    {
        $this->integration();
        $record = Integration::firstOrFail();
        if (in_array($dependency, ['current-address', 'pending-address'], true)) {
            $site = Site::create(['application' => 'meros', 'slug' => 'theme', 'title' => 'Theme', 'source' => 'composer']);
            $site->environments()->create([
                'name' => 'development', 'status' => 'ready',
                'url' => $dependency === 'current-address' ? 'https://theme.example.com' : 'http://localhost:18082',
                'pending_url' => $dependency === 'pending-address' ? 'https://theme.example.com' : null,
            ]);
        } elseif ($dependency === 'hostname') {
            $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
            $domain = $organization->domains()->create(['hostname' => 'customer.example', 'verification_token' => str_repeat('v', 64)]);
            $domain->cloudflareHostname()->create([
                'zone_id' => str_repeat('b', 32), 'request_key' => '11111111-1111-4111-8111-111111111111', 'state' => 'creating',
            ]);
        } elseif ($dependency === 'worker') {
            WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)])
                ->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        } else {
            $this->deployment();
        }
        $attributes = $record->getAttributes();
        foreach (['test', 'save'] as $operation) {
            $this->put('/integrations/cloudflare', [
                'service' => 'domains', 'operation' => $operation, 'enabled' => '1', 'zone_id' => str_repeat('c', 32),
            ])->assertSessionHasErrors('zone_id');
            $this->assertSame($attributes, $record->fresh()->getAttributes());
        }
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee('Domains and tunnels')
            ->assertSee('name="zone_id" value="'.str_repeat('b', 32).'"', false)
            ->assertDontSee('value="'.str_repeat('c', 32).'"', false);
        Http::assertNothingSent();
    }

    /**
     * Cover active addresses, pending cutovers and unresolved provider reservations.
     *
     * @return array<string, array{string}> Zone dependency cases.
     */
    public static function zoneDependencies(): array
    {
        return [
            'legacy current address without inventory' => ['current-address'],
            'pending address without inventory' => ['pending-address'],
            'unresolved custom hostname' => ['hostname'],
            'assigned worker' => ['worker'],
            'managed tunnel' => ['tunnel'],
        ];
    }

    /**
     * Allow harmless zone retesting with dependent sites and replacement without dependencies.
     *
     * @return void
     */
    public function test_zone_lock_allows_retesting_and_unlocks_after_dependencies_are_removed(): void
    {
        $this->integration();
        $record = Integration::firstOrFail();
        $site = Site::create(['application' => 'meros', 'slug' => 'theme', 'title' => 'Theme', 'source' => 'composer']);
        $environment = $site->environments()->create([
            'name' => 'development', 'status' => 'ready', 'url' => 'https://theme.example.com',
        ]);
        Http::fake(['api.cloudflare.com/*' => fn ($request) => Http::response(['success' => true, 'result' => [
            'id' => basename($request->url()), 'account' => ['id' => str_repeat('a', 32)], 'name' => 'example.com',
        ]])]);
        $this->put('/integrations/cloudflare', [
            'service' => 'domains', 'operation' => 'test', 'zone_id' => str_repeat('B', 32),
        ])->assertSessionHasNoErrors();
        $this->assertSame(str_repeat('b', 32), $record->fresh()->settings['zone_id']);
        $environment->delete();
        $this->put('/integrations/cloudflare', [
            'service' => 'domains', 'enabled' => '0', 'zone_id' => str_repeat('b', 32),
        ])->assertSessionHasErrors('enabled');
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertDontSee('id="cloudflare-zone-lock"', false);
        $this->put('/integrations/cloudflare', [
            'service' => 'domains', 'operation' => 'test', 'zone_id' => str_repeat('c', 32),
        ])->assertSessionHasNoErrors();
        $this->assertSame(str_repeat('c', 32), $record->fresh()->settings['zone_id']);
        Http::assertSentCount(2);
    }

    /**
     * Preserve all connection settings while tunnels or historical R2 backups still depend on them.
     *
     * @return void
     */
    public function test_disconnect_is_blocked_by_managed_tunnels_and_historical_r2_backups(): void
    {
        $this->integration();
        $record = Integration::firstOrFail();
        $attributes = $record->getAttributes();
        $deployment = $this->deployment();
        $this->delete('/integrations/cloudflare/connection', ['confirmed' => '1'])->assertSessionHasErrors('connection');
        $deployment->delete();
        SiteBackup::create(['worker_site_slug' => 'theme', 'site_slug' => 'theme', 'environment' => 'development',
            'storage_disk' => 'aeris-r2:'.str_repeat('a', 64)]);
        $this->delete('/integrations/cloudflare/connection', ['confirmed' => '1'])->assertSessionHasErrors('connection');
        $this->assertSame($attributes, $record->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    /**
     * Clear local configuration only after confirmation and keep environment fallback disabled.
     *
     * @return void
     */
    public function test_confirmed_disconnect_clears_all_cloudflare_configuration_without_provider_mutations(): void
    {
        $record = $this->connectedAccount();
        $this->delete('/integrations/cloudflare/connection')->assertSessionHasErrors('confirmed');
        $this->assertTrue($record->fresh()->connected());
        $this->delete('/integrations/cloudflare/connection', ['confirmed' => '1'])->assertSessionHasNoErrors();
        $record->refresh();
        $this->assertFalse($record->connected());
        $this->assertFalse($record->enabled);
        $this->assertSame([], $record->credentials);
        $this->assertSame(['connected', 'connection_revision'], array_keys($record->settings));
        config(['aeris.cloudflare_provisioning_enabled' => true, 'services.cloudflare.token' => 'environment-fallback']);
        $this->assertFalse(app(CloudflareApi::class)->provisioningEnabled());
        $this->get('/integrations/cloudflare')->assertSee('Test connection')->assertDontSee('Stored securely');
        Http::assertNothingSent();
    }

    /**
     * Keep historical credentials intact when a disconnected record still has dependent resources.
     *
     * @return void
     */
    public function test_reconnecting_cannot_erase_credentials_needed_by_existing_backups(): void
    {
        $record = $this->connectedAccount();
        $record->update(['settings' => array_replace($record->settings, ['connected' => false])]);
        $credentials = $record->credentials;
        SiteBackup::create(['worker_site_slug' => 'theme', 'site_slug' => 'theme', 'environment' => 'development',
            'storage_disk' => 'aeris-r2:'.str_repeat('a', 64)]);
        Http::fake(fn ($request) => Http::response(['success' => true,
            'result' => str_contains($request->url(), '/r2/buckets') ? ['buckets' => []] : []]));
        $data = ['account_id' => str_repeat('a', 32), 'token' => 'replacement-token'];
        $test = $this->postJson('/integrations/cloudflare/connection/test', $data)->assertOk();
        $this->post('/integrations/cloudflare/connection', $data + ['verification' => $test->json('verification')])
            ->assertSessionHasErrors('connection');
        $this->assertSame($credentials, $record->fresh()->credentials);
        $this->assertFalse($record->fresh()->connected());
        Http::assertSentCount(2);
    }

    public function test_dns_conflicts_do_not_change_existing_dns_or_tunnel_ingress(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $route = $deployment->routes()->create(['hostname' => 'dev.example.sites.example.com', 'origin' => 'http://localhost:18082', 'kind' => 'site']);
        Http::fake(['api.cloudflare.com/client/v4/zones/*/dns_records*' => Http::response([
            'success' => true, 'result' => [['name' => $route->hostname, 'type' => 'A', 'content' => '192.0.2.1']],
        ])]);
        try {
            app(CloudflareRouting::class)->reconcile($route);
            $this->fail('An unrelated DNS record was adopted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('already in use', $exception->getMessage());
        }
        Http::assertSentCount(1);
        $this->assertSame('error', $route->fresh()->state);
    }

    public function test_reconciliation_preserves_unmanaged_ingress_and_recovers_owned_dns_without_duplicates(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $route = $deployment->routes()->create(['hostname' => 'dev.example.sites.example.com', 'origin' => 'http://localhost:18082', 'kind' => 'site']);
        $existing = [
            'id' => str_repeat('c', 32), 'type' => 'CNAME', 'name' => $route->hostname,
            'content' => $deployment->tunnel_id.'.cfargotunnel.com', 'proxied' => true,
            'comment' => 'aeris:instance:route:'.$route->id,
        ];
        Http::fake(function ($request) use ($existing) {
            if (str_contains($request->url(), '/dns_records')) {
                return Http::response(['success' => true, 'result' => [$existing]]);
            }
            if ($request->method() === 'GET') {
                return Http::response(['success' => true, 'result' => ['config' => [
                    'ingress' => [['hostname' => 'other.example.com', 'service' => 'http://localhost:9000'], ['service' => 'http_status:404']],
                    'warp-routing' => ['enabled' => true],
                ]]]);
            }

            return Http::response(['success' => true, 'result' => []]);
        });
        app(CloudflareRouting::class)->reconcile($route);
        $this->assertSame('configured', $route->fresh()->state);
        $this->assertSame($existing['id'], $route->fresh()->dns_id);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request['config']['ingress'] === [
                ['hostname' => $route->hostname, 'service' => $route->origin],
                ['hostname' => 'other.example.com', 'service' => 'http://localhost:9000'],
                ['service' => 'http_status:404'],
            ] && $request['config']['warp-routing']['enabled'] === true);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_new_tunnel_with_empty_initial_configuration_can_publish_its_first_route(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $route = $deployment->routes()->create(['hostname' => 'dev.example.sites.example.com', 'origin' => 'http://localhost:18082', 'kind' => 'site']);
        Http::fake(function ($request) use ($deployment) {
            if (str_contains($request->url(), '/dns_records')) {
                return Http::response(['success' => true, 'result' => $request->method() === 'GET'
                    ? [] : $request->data() + ['id' => str_repeat('c', 32)]]);
            }

            return Http::response(['success' => true, 'result' => $request->method() === 'GET'
                ? ['tunnel_id' => $deployment->tunnel_id, 'version' => 0, 'config' => null, 'source' => 'cloudflare']
                : $request->data()]);
        });
        app(CloudflareRouting::class)->reconcile($route);
        $this->assertSame('configured', $route->fresh()->state);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['config']['ingress'] === [
            ['hostname' => $route->hostname, 'service' => $route->origin], ['service' => 'http_status:404'],
        ]);
    }

    public function test_secondary_zone_is_verified_and_routes_keep_it_after_deactivation(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $integration = Integration::firstOrFail();
        $secondary = str_repeat('c', 32);
        $dnsId = str_repeat('d', 32);
        $endpoint = route('integrations.cloudflare.zones.update');
        $token = 'secondary-zone-token';
        Http::fake(function ($request) use ($secondary, $dnsId, $deployment, $token) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_starts_with($path, "/client/v4/zones/$secondary")) {
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.$token));
                $result = match ([$request->method(), $path]) {
                    ['GET', "/client/v4/zones/$secondary"] => [
                        'id' => $secondary, 'name' => 'secondary.test', 'status' => 'active', 'account' => ['id' => $deployment->account_id],
                    ],
                    ['GET', "/client/v4/zones/$secondary/dns_records"] => [],
                    ['POST', "/client/v4/zones/$secondary/dns_records"] => $request->data() + ['id' => $dnsId],
                    ['DELETE', "/client/v4/zones/$secondary/dns_records/$dnsId"] => ['id' => $dnsId],
                };
            } else {
                $this->assertStringContainsString('/cfd_tunnel/'.$deployment->tunnel_id.'/configurations', $path);
                $this->assertFalse($request->hasHeader('Authorization', 'Bearer '.$token));
                $result = $request->method() === 'GET' ? ['config' => ['ingress' => [['service' => 'http_status:404']]]] : [];
            }

            return Http::response(['success' => true, 'result' => $result]);
        });

        $this->post($endpoint, ['action' => 'activate', 'zone_id' => $secondary])->assertSessionHasErrors('zone_id');
        $this->post($endpoint, ['action' => 'test', 'zone_id' => $secondary, 'zone_token' => $token])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['type'] === 'TXT'
            && str_ends_with($request['name'], '.secondary.test'));
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), "/dns_records/$dnsId"));
        $zones = app(CloudflareZones::class);
        $this->assertArrayNotHasKey($secondary, $zones->options());
        $page = $this->get('/settings/integrations/cloudflare')->assertOk()->assertSee('secondary.test')
            ->assertSee('DNS write access verified')->assertDontSee($token)
            ->assertSee('<input type="hidden" name="action" value="activate">', false);
        $this->assertMatchesRegularExpression('/type="checkbox" aria-label="Use secondary\.test for new sites"\s+x-on:change/', $page->getContent());
        $this->assertStringNotContainsString($token, $integration->fresh()->getRawOriginal('credentials'));

        $this->post($endpoint, ['action' => 'activate', 'zone_id' => $secondary])->assertSessionHasNoErrors();
        $this->post($endpoint, ['action' => 'default', 'zone_id' => $secondary])->assertSessionHasNoErrors();
        $this->assertSame($secondary, $zones->select(null));
        $this->assertSame($deployment->zone_id, $integration->fresh()->settings['zone_id']);

        $routing = app(CloudflareRouting::class);
        $route = $routing->reserve($deployment, 'example.secondary.test', 'http://localhost:18082', 'site', zoneId: $secondary);
        $this->post($endpoint, ['action' => 'deactivate', 'zone_id' => $secondary])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey($secondary, $zones->options());
        $this->assertNull($zones->defaultId());
        $this->assertSame('https://example-stage.secondary.test', $routing->automaticSiteUrl('example', 'staging', $secondary));
        $routing->reconcile($route);
        $this->assertSame('configured', $route->fresh()->state);
        $this->assertSame($secondary, $route->fresh()->dnsZoneId());
    }

    public function test_zone_with_read_only_main_token_cannot_be_activated(): void
    {
        $this->integration();
        $zone = str_repeat('c', 32);
        Http::fake(function ($request) use ($zone) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.str_repeat('r', 32)));
            if ($request->method() === 'POST') {
                return Http::response(['success' => false], 403);
            }

            return Http::response(['success' => true, 'result' => [
                'id' => $zone, 'name' => 'readonly.test', 'status' => 'active', 'account' => ['id' => str_repeat('a', 32)],
            ]]);
        });

        $this->post(route('integrations.cloudflare.zones.update'), ['action' => 'test', 'zone_id' => $zone])->assertSessionHasErrors('zone_id');
        $this->assertArrayNotHasKey($zone, app(CloudflareZones::class)->records(Integration::firstOrFail()));
        Http::assertSentCount(2);
    }

    public function test_hosting_zone_can_be_removed_only_when_unused(): void
    {
        $this->integration();
        $primary = str_repeat('b', 32);
        $unused = str_repeat('c', 32);
        $integration = Integration::firstOrFail();
        $integration->update([
            'credentials' => $integration->credentials + ['zone_tokens' => [$unused => str_repeat('z', 32)]],
            'settings' => $integration->settings + ['default_hosting_zone_id' => $unused, 'hosting_zones' => [
                $primary => ['name' => 'example.com', 'verified' => true, 'active' => true, 'dns_verified' => true],
                $unused => ['name' => 'unused.test', 'verified' => true, 'active' => true, 'dns_verified' => true],
            ]],
        ]);
        Site::create(['application' => 'meros', 'slug' => 'legacy', 'title' => 'Legacy']);
        $endpoint = route('integrations.cloudflare.zones.update');

        $this->get('/settings/integrations/cloudflare')->assertOk()
            ->assertSee('aria-label="Remove unused.test" x-on:click', false)
            ->assertSee('aria-label="Remove example.com" aria-description', false);
        $this->post($endpoint, ['action' => 'remove', 'zone_id' => $primary])->assertSessionHasErrors('zone_id');
        $this->post($endpoint, ['action' => 'remove', 'zone_id' => $unused])->assertSessionHasNoErrors();

        $integration->refresh();
        $this->assertSame([$primary], array_keys($integration->settings['hosting_zones']));
        $this->assertNull($integration->settings['default_hosting_zone_id']);
        $this->assertArrayNotHasKey($unused, $integration->credentials['zone_tokens']);
        $this->assertSame($primary, $integration->settings['zone_id']);
    }

    #[DataProvider('routeKinds')]
    public function test_stale_reconciliation_does_not_restore_a_deleting_route(string $kind): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $route = $deployment->routes()->create(['hostname' => 'site.example.com', 'origin' => 'http://localhost:18082',
            'kind' => $kind, 'state' => 'configured']);
        $deployment->routes()->whereKey($route->id)->update(['state' => 'deleting']);
        Http::fake();
        try {
            $routing = app(CloudflareRouting::class);
            $kind === 'custom' ? $routing->reconcileCustomHost($route) : $routing->reconcile($route);
            $this->fail('A deleting route was reconciled from a stale snapshot.');
        } catch (CloudflareOperationException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame('deleting', $route->fresh()->state);
        Http::assertNothingSent();
    }

    public static function routeKinds(): array
    {
        return ['vanity' => ['site'], 'custom' => ['custom']];
    }

    /**
     * Provision organization sites after confirming the worker tunnel.
     *
     * @param  bool  $public  Whether the worker publishes sites through Cloudflare.
     * @param  bool  $existing  Whether a managed tunnel is already registered.
     * @return void
     */
    #[DataProvider('siteTypes')]
    public function test_worker_address_policy_controls_organization_site_provisioning(bool $public, bool $existing): void
    {
        config(['services.aeris_worker.token' => str_repeat('w', 32), 'aeris.user_site_provisioning_enabled' => true,
            'aeris.users_enabled' => true]);
        $this->integration();
        $integration = Integration::firstOrFail();
        $settings = $integration->settings;
        $settings['automatic_domains'] = true;
        $settings['base_domain'] = 'sites.example.com';
        $integration->update(['settings' => $settings]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $id = '12345678-1234-1234-1234-123456789abc';
        if ($existing) {
            $deployment = $this->deployment();
            $deployment->update(['worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id]);
        }
        $worker->forceFill(['cloudflare_enabled' => $public])->saveOrFail();
        $organization = Organization::create(['name' => 'User', 'slug' => 'user']);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $user = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $running = $existing;
        Http::fake(function ($request) use ($id, &$running) {
            if (str_ends_with($request->url(), '/v1/cloudflare/connector')) {
                if ($request->method() === 'PUT') {
                    $running = true;
                }

                return Http::response(['available' => true, 'running' => $running, 'enabled' => $running]
                    + ($running ? ['tunnel_id' => $id] : []));
            }
            if (str_ends_with($request->url(), '/token')) {
                return Http::response(['success' => true, 'result' => str_repeat('t', 32)]);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/cfd_tunnel')) {
                return Http::response(['success' => true, 'result' => ['id' => $id, 'name' => $request['name']]]);
            }
            if (str_ends_with($request->url(), '/v1/sites')) {
                $this->assertSame('https://example-dev.example.com', $request['public_url']);
                $this->assertTrue($request['managed_ingress']);

                return Http::response(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 45678,
                    'url' => $request['public_url'], 'status' => 'provisioning', 'error' => null,
                    'resources' => $request['resources']], 202);
            }
            if (str_contains($request->url(), '/dns_records')) {
                return Http::response(['success' => true, 'result' => $request->method() === 'GET' ? [] : $request->data() + ['id' => str_repeat('c', 32)]]);
            }
            if (str_contains($request->url(), '/configurations')) {
                return Http::response(['success' => true, 'result' => $request->method() === 'GET'
                    ? ['config' => ['ingress' => [['service' => 'http_status:404']]]]
                    : $request->data()]);
            }

            return Http::response(['success' => true, 'result' => ['id' => str_repeat('b', 32), 'name' => 'example.com', 'account' => ['id' => str_repeat('a', 32)]]]);
        });
        $response = $this->post("/organizations/{$organization->id}/sites", ['slug' => 'example', 'title' => 'Example',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0,
            'worker_connection_id' => $worker->id])->assertRedirect();

        $response->assertSessionHasNoErrors();
        $this->assertTrue($worker->fresh()->cloudflare_enabled);
        $this->assertDatabaseHas('site_environments', ['name' => 'development',
            'url' => 'https://example-dev.example.com', 'port' => 45678, 'worker_claim_confirmed' => true]);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => 'example-dev.example.com']);
        $this->assertDatabaseHas('cloudflare_routes', ['hostname' => 'example-dev.example.com', 'origin' => 'http://localhost:45678', 'state' => 'configured']);
    }

    /**
     * Distinguish an enabled worker from one whose existing tunnel needs enabling.
     *
     * @return array<string, array{bool}> Worker address policies.
     */
    public static function siteTypes(): array
    {
        return ['cloudflare' => [true, true], 'disabled-existing-tunnel' => [false, true], 'new-tunnel' => [false, false]];
    }

    public function test_automatic_tunnel_is_created_and_started_on_its_worker(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $id = '12345678-1234-1234-1234-123456789abc';
        $running = false;
        Http::fake(function ($request) use ($id, &$running) {
            if (str_ends_with($request->url(), '/v1/cloudflare/connector')) {
                if ($request->method() === 'PUT') {
                    $running = true;
                }

                return Http::response(['available' => true, 'running' => $running, 'enabled' => $running]
                    + ($running ? ['tunnel_id' => $id] : []));
            }
            if (str_ends_with($request->url(), '/token')) {
                return Http::response(['success' => true, 'result' => str_repeat('t', 32)]);
            }

            return Http::response(['success' => true, 'result' => ['id' => $id, 'name' => $request['name'] ?? 'aeris']]);
        });
        $this->put("/integrations/cloudflare/workers/{$worker->id}", ['mode' => 'cloudflare'])->assertSessionHasNoErrors();
        $deployment = CloudflareDeployment::where('worker_connection_id', $worker->id)->firstOrFail();
        $this->assertSame('running', $deployment->state);
        $this->assertSame($id, $deployment->tunnel_id);
        $this->assertTrue($worker->fresh()->cloudflare_compatible);
        $this->assertTrue($worker->fresh()->cloudflare_connector_status['running']);
        $this->assertTrue($worker->fresh()->cloudflare_enabled);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request->url() === 'https://worker.example/v1/cloudflare/connector' && $request['tunnel_id'] === $id);
    }

    public function test_unavailable_cloudflared_does_not_create_a_tunnel(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        Http::fake(['worker.example/*' => Http::response(['available' => false, 'running' => false])]);
        try {
            app(CloudflareRouting::class)->ensureWorkerTunnel($worker->id);
            $this->fail('Provisioning succeeded without cloudflared.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('Install cloudflared', $exception->getMessage());
        }
        $this->assertDatabaseCount('cloudflare_deployments', 0);
        Http::assertSentCount(1);
    }

    public function test_uncertain_automatic_tunnel_creation_does_not_retry_the_provider_mutation(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $providerAttempts = 0;
        Http::fake(function ($request) use (&$providerAttempts) {
            if (str_ends_with($request->url(), '/v1/cloudflare/connector')) {
                return Http::response(['available' => true, 'running' => false]);
            }

            $providerAttempts++;
            throw new ConnectionException('timeout');
        });
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                app(CloudflareRouting::class)->ensureWorkerTunnel($worker->id);
                $this->fail('An uncertain tunnel creation was accepted.');
            } catch (CloudflareOperationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
        $this->assertDatabaseHas('cloudflare_deployments', ['worker_connection_id' => $worker->id, 'state' => 'uncertain']);
        $this->assertSame(1, $providerAttempts);
    }

    #[DataProvider('uncertainCreationCases')]
    public function test_check_and_fix_settles_an_uncertain_tunnel_by_its_unique_name(bool $exists, bool $cleanup, ?string $outcome): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['cleanup_pending' => $cleanup]]);
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $tunnel = '11111111-2222-3333-4444-555555555555';
        $deployment->update(['worker_connection_id' => $worker->id, 'tunnel_id' => null, 'state' => 'uncertain', 'error' => 'timeout']);
        $creates = 0;
        Http::fake(function ($request) use ($deployment, $exists, $tunnel, &$creates) {
            if ($request->method() === 'GET' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/cfd_tunnel')) {
                return Http::response(['success' => true, 'result' => $exists ? [['name' => $deployment->name, 'id' => $tunnel]] : []]);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/cfd_tunnel')) {
                $creates++;

                return Http::response(['success' => true, 'result' => ['name' => $deployment->name, 'id' => $tunnel]]);
            }

            throw new ConnectionException('stop after settling');
        });
        $response = $this->post("/integrations/cloudflare/tunnels/{$deployment->id}/repair");
        $this->assertSame($exists || $cleanup ? 0 : 1, $creates);
        if ($outcome === 'forgotten') {
            $response->assertSessionHasNoErrors()->assertSessionHas('status', Copy::text('messages.cloudflare.routing.actions.fix.forgotten'));
            $this->assertNull($deployment->fresh());

            return;
        }
        $this->assertSame($tunnel, $deployment->fresh()->tunnel_id);
        $this->assertSame('configured', $deployment->fresh()->state);
        $response->assertSessionHasErrors('integration');
    }

    public static function uncertainCreationCases(): array
    {
        return [
            'adopts the existing tunnel' => [true, false, 'adopted'],
            'creates a missing tunnel' => [false, false, 'created'],
            'forgets a missing tunnel during cleanup' => [false, true, 'forgotten'],
        ];
    }

    public function test_check_and_fix_waits_for_a_tunnel_operation_that_may_still_be_running(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $deployment->update(['tunnel_id' => null, 'state' => 'creating', 'error' => null]);
        Http::fake();
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee(Copy::text('pages.integrations.cloudflare.tunnel-fix-wait'))
            ->assertDontSee(route('integrations.cloudflare.tunnels.repair', $deployment), false);
        $this->post("/integrations/cloudflare/tunnels/{$deployment->id}/repair")
            ->assertSessionHasErrors(['integration' => Copy::text('messages.cloudflare.routing.service.tunnel-operation-in-progress')]);
        Http::assertNothingSent();
        $this->travel(3)->minutes();
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee(Copy::text('pages.integrations.cloudflare.tunnel-fix-help.creating'))
            ->assertSee(route('integrations.cloudflare.tunnels.repair', $deployment), false);
    }

    public function test_connector_start_fences_concurrent_stop_and_retains_uncertain_worker_outcome(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment->update(['worker_connection_id' => $worker->id]);
        $routing = app(CloudflareRouting::class);
        Http::fake(function ($request) use ($deployment, $routing) {
            if (str_ends_with($request->url(), '/token')) {
                return Http::response(['success' => true, 'result' => str_repeat('t', 32)]);
            }
            if ($request->method() === 'GET') {
                return Http::response(['available' => true, 'running' => true, 'tunnel_id' => $deployment->tunnel_id]);
            }
            try {
                $routing->stop($deployment);
                $this->fail('A concurrent stop bypassed the start fence.');
            } catch (CloudflareOperationException $exception) {
                $this->assertStringContainsString('Resolve', $exception->getMessage());
            }
            throw new ConnectionException('timeout');
        });
        try {
            $routing->start($deployment);
            $this->fail('An uncertain connector start was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame('starting', $deployment->fresh()->state);
        $this->post("/integrations/cloudflare/tunnels/{$deployment->id}/repair")->assertSessionHasNoErrors()
            ->assertSessionHas('status', Copy::text('messages.cloudflare.routing.actions.fix.connector'));
        $this->assertSame('running', $deployment->fresh()->state);
        Http::assertSentCount(2);
    }

    public function test_deletion_fences_new_routes_and_retains_an_unconfirmed_stop(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment->update(['worker_connection_id' => $worker->id]);
        $routing = app(CloudflareRouting::class);
        Http::fake(function ($request) use ($deployment, $routing) {
            if (str_contains($request->url(), '/zones/')) {
                return Http::response(['success' => true, 'result' => [
                    'id' => $deployment->zone_id, 'name' => 'example.com', 'account' => ['id' => $deployment->account_id],
                ]]);
            }
            try {
                $routing->reserve($deployment, 'site.example.com', 'http://localhost:18082', 'site');
                $this->fail('A route was reserved while the tunnel was being deleted.');
            } catch (CloudflareOperationException $exception) {
                $this->assertStringContainsString('Resolve', $exception->getMessage());
            }
            throw new ConnectionException('timeout');
        });
        try {
            $routing->delete($deployment, $deployment->name);
            $this->fail('An uncertain connector stop was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame('deleting', $deployment->fresh()->state);
        $this->assertDatabaseCount('cloudflare_routes', 0);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/cfd_tunnel/'));
    }

    public function test_confirmed_tunnel_deletion_forgets_its_disabled_worker_connector(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment->update(['worker_connection_id' => $worker->id]);
        $operations = [];
        Http::fake(function ($request) use ($deployment, &$operations) {
            $operations[] = $request->method().' '.parse_url($request->url(), PHP_URL_HOST);
            if (str_contains($request->url(), '/cfd_tunnel/')) {
                return Http::response(['success' => true, 'result' => ['id' => $deployment->tunnel_id]]);
            }

            return Http::response($request->method() === 'DELETE'
                ? ['running' => false, 'enabled' => false, 'tunnel_id' => $deployment->tunnel_id]
                : ['running' => false, 'enabled' => false]);
        });
        app(CloudflareRouting::class)->delete($deployment, $deployment->name);
        $this->assertSame(['DELETE worker.example', 'DELETE api.cloudflare.com', 'POST worker.example'], $operations);
        $this->assertNull($deployment->fresh());
    }

    #[DataProvider('deletionRecoveryCases')]
    public function test_interrupted_deletion_is_fixed_without_repeating_a_mutation(bool $exists): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment->update(['worker_connection_id' => $worker->id, 'state' => 'deleting']);
        Http::fake(function ($request) use ($deployment, $exists) {
            if ($request->method() === 'POST') {
                return Http::response(['available' => true, 'running' => false, 'enabled' => false]);
            }

            return str_contains($request->url(), '/cfd_tunnel')
                ? Http::response(['success' => true, 'result' => $exists ? [['name' => $deployment->name, 'id' => $deployment->tunnel_id]] : []])
                : Http::response(['available' => true, 'running' => false, 'enabled' => false, 'tunnel_id' => $deployment->tunnel_id]);
        });
        $this->post("/integrations/cloudflare/tunnels/{$deployment->id}/repair")->assertSessionHasErrors('integration');
        Http::assertNothingSent();
        $deployment->update(['error' => 'Tunnel deletion could not be confirmed.']);
        $this->post("/integrations/cloudflare/tunnels/{$deployment->id}/repair")->assertSessionHasNoErrors()
            ->assertSessionHas('status', Copy::text('messages.cloudflare.routing.actions.fix.'.($exists ? 'kept' : 'deleted')));
        if ($exists) {
            $this->assertSame('configured', $deployment->fresh()->state);
        } else {
            $this->assertNull($deployment->fresh());
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
        Http::assertSentCount($exists ? 2 : 3);
    }

    public static function deletionRecoveryCases(): array
    {
        return ['tunnel exists' => [true], 'tunnel absent' => [false]];
    }

    public function test_automatic_tunnel_does_not_replace_an_unowned_disabled_connector(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        Http::fake(['worker.example/*' => Http::response(['available' => true, 'running' => false,
            'enabled' => false, 'tunnel_id' => '22345678-1234-1234-1234-123456789abc'])]);
        try {
            app(CloudflareRouting::class)->ensureWorkerTunnel($worker->id);
            $this->fail('An unowned disabled connector was replaced.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('already has a managed connector', $exception->getMessage());
        }
        $this->assertDatabaseCount('cloudflare_deployments', 0);
        Http::assertSentCount(1);
    }

    /**
     * Create a connected account before either service is configured.
     *
     * @param  string  $token  Saved test management credential.
     * @return Integration The connected account.
     */
    private function connectedAccount(string $token = 'read-token'): Integration
    {
        return Integration::create([
            'provider' => 'cloudflare', 'enabled' => false,
            'credentials' => ['token' => $token, 'write_token' => $token],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32),
                'domains_enabled' => false, 'zone_verified' => false, 'storage_enabled' => false],
        ]);
    }

    public function test_deleted_worker_tunnel_blocks_provisioning_and_is_flagged(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment = $this->deployment();
        $deployment->update(['worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id, 'state' => 'running']);
        Http::fake(function ($request) use ($deployment) {
            if (str_ends_with($request->url(), '/v1/cloudflare/connector')) {
                return Http::response(['available' => true, 'running' => true, 'tunnel_id' => $deployment->tunnel_id]);
            }

            return Http::response(['success' => true, 'result' => ['id' => $deployment->tunnel_id, 'name' => 'aeris-test',
                'status' => 'down', 'deleted_at' => '2026-12-14T22:25:38Z']]);
        });

        try {
            app(CloudflareRouting::class)->ensureWorkerTunnel($worker->id);
            $this->fail('A deleted tunnel must block provisioning.');
        } catch (CloudflareOperationException $exception) {
            $this->assertSame(Copy::text('messages.cloudflare.routing.service.the-worker-tunnel-is-missing-in-cloudflare'), $exception->getMessage());
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
        $this->assertNotNull($deployment->fresh()->error);

        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee(Copy::text('pages.integrations.cloudflare.tunnel-health.missing'))
            ->assertSee(Copy::text('pages.integrations.cloudflare.tunnel-missing-help'))
            ->assertSee(route('integrations.cloudflare.tunnels.repair', $deployment), false)
            ->assertSee(Copy::text('pages.integrations.cloudflare.action-replace-tunnel'));
    }

    public function test_failed_route_offers_retry_in_needs_attention(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Theme', 'slug' => 'theme']);
        $environment = $site->environments()->create(['name' => 'development', 'url' => 'http://localhost:18082', 'port' => 18082, 'status' => 'ready']);
        $route = $deployment->routes()->create(['kind' => 'site', 'hostname' => 'theme.example.com', 'site_environment_id' => $environment->id,
            'origin' => 'http://localhost:18082', 'state' => 'error', 'error' => 'DNS update failed']);
        Http::fake();
        $this->get(route('organizations.sites.show', [$organization, $site]))->assertOk()
            ->assertSee('DNS update failed')
            ->assertSee(route('integrations.cloudflare.routes.retry', $route), false);
        $route->update(['state' => 'configured', 'error' => null]);
        $this->post(route('integrations.cloudflare.routes.retry', $route))
            ->assertSessionHasErrors(['integration' => Copy::text('pages.shared.issues.outcomes.changed')]);
        Http::assertNothingSent();
    }

    public function test_missing_tunnel_is_replaced_and_routes_repointed(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment = $this->deployment();
        $deployment->update(['worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id, 'state' => 'running']);
        $old = $deployment->tunnel_id;
        $new = '87654321-4321-4321-4321-cba987654321';
        $route = $deployment->routes()->create(['kind' => 'site', 'hostname' => 'example-dev.example.com',
            'origin' => 'http://localhost:45678', 'state' => 'error', 'error' => 'Tunnel missing']);
        $marker = 'aeris:instance:route:'.$route->id;
        $connector = ['available' => true, 'running' => false, 'enabled' => true, 'tunnel_id' => $old];
        $dns = ['id' => str_repeat('d', 32), 'type' => 'CNAME', 'name' => 'example-dev.example.com', 'proxied' => true,
            'comment' => $marker, 'content' => $old.'.cfargotunnel.com'];
        $ingress = null;
        Http::fake(function ($request) use (&$connector, &$dns, &$ingress, $old, $new) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/cloudflare/connector')) {
                $connector = match ($request->method()) {
                    'DELETE' => ['running' => false, 'enabled' => false] + $connector,
                    'POST' => ['available' => true, 'running' => false, 'enabled' => false, 'tunnel_id' => null],
                    'PUT' => ['available' => true, 'running' => true, 'enabled' => true, 'tunnel_id' => $request['tunnel_id']],
                    default => $connector,
                };

                return Http::response(array_filter($connector, fn ($value) => $value !== null));
            }
            if (str_contains($url, "/cfd_tunnel/$old")) {
                return Http::response(['success' => false, 'errors' => [['code' => 1055]]], 404);
            }
            if (str_ends_with($url, '/cfd_tunnel') && $request->method() === 'POST') {
                return Http::response(['success' => true, 'result' => ['id' => $new, 'name' => $request['name']]]);
            }
            if (str_ends_with($url, "/cfd_tunnel/$new/token")) {
                return Http::response(['success' => true, 'result' => str_repeat('t', 32)]);
            }
            if (str_ends_with($url, "/cfd_tunnel/$new/configurations")) {
                if ($request->method() === 'PUT') {
                    $ingress = $request['config']['ingress'];

                    return Http::response(['success' => true, 'result' => $request->data()]);
                }

                return Http::response(['success' => true, 'result' => $ingress === null
                    ? ['tunnel_id' => $new, 'version' => 0, 'source' => 'cloudflare', 'config' => null]
                    : ['config' => ['ingress' => $ingress]]]);
            }
            if (str_contains($url, '/dns_records')) {
                if ($request->method() === 'PATCH') {
                    $dns['content'] = $request['content'];
                }

                return Http::response(['success' => true, 'result' => $request->method() === 'GET' ? [$dns] : $dns]);
            }

            return Http::response(['success' => true, 'result' => ['id' => $new, 'name' => 'aeris', 'status' => 'healthy']]);
        });

        $this->post("/integrations/cloudflare/tunnels/{$deployment->id}/repair")->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', Copy::text('messages.cloudflare.routing.actions.fix.replaced', ['restored' => 1]));

        $deployment->refresh();
        $this->assertSame($new, $deployment->tunnel_id);
        $this->assertSame('running', $deployment->state);
        $this->assertNull($deployment->error);
        $this->assertNotSame('aeris-test', $deployment->name);
        $this->assertSame($new, $connector['tunnel_id']);
        $this->assertSame($new.'.cfargotunnel.com', $dns['content']);
        $this->assertSame(['hostname' => 'example-dev.example.com', 'service' => 'http://localhost:45678'], $ingress[0]);
        $this->assertSame('configured', $route->fresh()->state);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/cloudflare/connector')
            && $request['tunnel_id'] === $old);
    }

    private function integration(): void
    {
        Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => str_repeat('r', 32), 'write_token' => str_repeat('w', 32)],
            'settings' => ['account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
                'zone_name' => 'example.com', 'instance_id' => 'instance'],
        ]);
    }

    private function deployment(): CloudflareDeployment
    {
        return CloudflareDeployment::create([
            'worker_key' => 'default', 'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'tunnel_id' => '12345678-1234-1234-1234-123456789abc', 'name' => 'aeris-test', 'state' => 'configured',
        ]);
    }
}

class CloudflareSmtpTestStream extends AbstractStream
{
    /** @var list<string> */
    public array $commands = [];

    /**
     * Queue an isolated SMTP server transcript.
     *
     * @param  list<string>  $responses  Server responses.
     * @return void
     */
    public function __construct(private array $responses) {}

    /** @return void */
    public function initialize(): void {}

    /** @return bool */
    public function isTLS(): bool
    {
        return true;
    }

    /**
     * Record a command without making a network request.
     *
     * @param  string  $bytes  Command bytes.
     * @param  bool  $debug  Whether debug output is enabled.
     * @return void
     */
    public function write(string $bytes, bool $debug = true): void
    {
        $this->commands[] = $bytes;
    }

    /** @return string */
    public function readLine(): string
    {
        return array_shift($this->responses) ?? '';
    }

    /** @return string */
    protected function getReadConnectionDescription(): string
    {
        return 'isolated SMTP test';
    }
}
