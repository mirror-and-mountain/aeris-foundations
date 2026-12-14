<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareStatus;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Portal\Models\PortalSetting;
use Mockery;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class PortalSettingsTest extends TestCase
{
    private const LOGO_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==';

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
        Storage::fake('local');
    }

    public function test_default_branding_is_available_without_saving_settings(): void
    {
        $this->get('/settings')->assertOk()->assertSee('Aeris')
            ->assertSee('<link rel="icon" href="'.asset('favicon.ico').'">', false);
        $this->assertDatabaseCount('portal_settings', 0);
        $this->get('/branding/logo')->assertNotFound();
    }

    /**
     * Use the host's stylesheet on both portal and sign-in pages.
     *
     * @return void
     */
    public function test_custom_stylesheet_replaces_the_package_styles_on_both_layouts(): void
    {
        config(['aeris.stylesheet' => '/build/portal-custom.css']);
        $this->get('/settings')->assertOk()
            ->assertSee('href="/build/portal-custom.css?v=', false)
            ->assertDontSee(asset('vendor/aeris/css/aeris.css'), false);

        auth('web')->logout();
        $this->get('/login')->assertOk()
            ->assertSee('href="/build/portal-custom.css?v=', false)
            ->assertDontSee(asset('vendor/aeris/css/aeris.css'), false);
    }

    public function test_local_creation_can_be_disabled_without_disabling_operator_access_or_organizations(): void
    {
        Http::fake();
        $this->put('/settings/features', [
            'organizations_enabled' => 'enabled',
            'local_site_creation_enabled' => 'disabled',
        ])->assertRedirect('/settings/features')->assertSessionHasNoErrors();

        $this->get('/settings/features')->assertOk()->assertDontSee('User sign-in')
            ->assertDontSee('Experimental user sign-in')
            ->assertSee('<p class="configuration-notice">', false)
            ->assertDontSee('href="'.route('sites.local').'"', false);
        $this->get('/')->assertOk()->assertDontSee('Manage local sites');
        $this->get('/organizations')->assertOk();
        $this->get('/user/login')->assertNotFound();
        $this->get('/security')->assertRedirect('/confirm-password');
        $this->get('/sites/create')->assertNotFound();
        $this->post('/sites', [])->assertNotFound();
        Http::assertNothingSent();
        $this->assertDatabaseCount('sites', 0);
    }

    public function test_local_creation_override_can_be_reset_and_omitted_legacy_feature_updates_preserve_it(): void
    {
        config(['aeris.local_site_creation_enabled' => false]);
        $this->put('/settings/features', [
            'organizations_enabled' => 'default', 'local_site_creation_enabled' => 'enabled',
        ])->assertSessionHasNoErrors();
        $this->get('/sites/create')->assertOk();

        $this->put('/settings/features', ['organizations_enabled' => 'enabled'])->assertSessionHasNoErrors();
        $this->get('/sites/create')->assertOk();
        $this->put('/settings/features', [
            'organizations_enabled' => 'enabled', 'local_site_creation_enabled' => 'default',
        ])->assertSessionHasNoErrors();
        $this->get('/sites/create')->assertNotFound();
        $this->assertNull(PortalSetting::current()->local_site_creation_enabled);
    }

    /**
     * Require a connected, verified and writable Cloudflare domain service for demo sites.
     *
     * @return void
     */
    public function test_demo_feature_requires_cloudflare_domains_and_preserves_omitted_changes(): void
    {
        $input = ['organizations_enabled' => 'default', 'demo_site_enabled' => 'enabled'];
        $this->put('/settings/features', $input)->assertSessionHasErrors('demo_site_enabled');
        $integration = Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['connected' => true, 'domains_enabled' => true, 'zone_verified' => false,
                'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32), 'zone_name' => 'example.test'],
        ]);
        $this->put('/settings/features', $input)->assertSessionHasErrors('demo_site_enabled');
        $integration->settings = array_merge($integration->settings, ['zone_verified' => true]);
        $integration->credentials = ['token' => 'read-token'];
        $integration->saveOrFail();
        $this->put('/settings/features', $input)->assertSessionHasErrors('demo_site_enabled');
        $integration->credentials = ['token' => 'read-token', 'write_token' => 'write-token'];
        $integration->saveOrFail();
        $integration->settings = array_merge($integration->settings, ['zone_name' => '']);
        $integration->saveOrFail();
        $this->put('/settings/features', $input)->assertSessionHasErrors('demo_site_enabled');
        $integration->settings = array_merge($integration->settings, ['zone_name' => 'example.test']);
        $integration->saveOrFail();
        $this->put('/settings/features', $input)->assertSessionHasNoErrors();
        $this->assertTrue(PortalSetting::current()->demo_site_enabled);
        $this->put('/settings/features', ['organizations_enabled' => 'enabled'])->assertSessionHasNoErrors();
        $this->assertTrue(PortalSetting::current()->demo_site_enabled);
        $this->put('/settings/features', ['organizations_enabled' => 'enabled', 'demo_site_enabled' => 'disabled'])
            ->assertSessionHasNoErrors();
        $this->assertFalse(PortalSetting::current()->demo_site_enabled);
    }

    /**
     * Restrict demo settings to the enabled feature and validate worker-compatible input.
     *
     * @return void
     */
    public function test_demo_settings_are_gated_and_validate_lifetime_and_tables(): void
    {
        $this->get('/settings/demo')->assertNotFound();
        $settings = PortalSetting::create(['portal_name' => 'Aeris', 'demo_site_enabled' => true]);
        $this->get('/settings/demo')->assertOk()->assertSee('value="3600"', false)
            ->assertSee('WordPress users and user metadata are always reset');
        $this->put('/settings/demo', ['demo_lifetime_seconds' => 0])->assertSessionHasErrors('demo_lifetime_seconds');
        $this->put('/settings/demo', ['demo_lifetime_seconds' => 3600, 'demo_reset_tables' => "wp_logs\nwp_logs"])
            ->assertSessionHasErrors('demo_reset_tables');
        $this->put('/settings/demo', ['demo_lifetime_seconds' => 3600, 'demo_reset_tables' => 'wp-invalid'])
            ->assertSessionHasErrors('demo_reset_tables');
        $this->put('/settings/demo', ['demo_lifetime_seconds' => 7200, 'demo_reset_tables' => "wp_logs\nwp_orders"])
            ->assertRedirect('/settings/demo')->assertSessionHasNoErrors();
        $this->assertSame(7200, $settings->fresh()->demo_lifetime_seconds);
        $this->assertSame(['wp_logs', 'wp_orders'], $settings->fresh()->demo_reset_tables);
        $settings->update(['demo_site_enabled' => false]);
        $this->put('/settings/demo', ['demo_lifetime_seconds' => 10])->assertNotFound();
    }

    public function test_branding_and_uploaded_logo_are_saved_and_displayed(): void
    {
        $this->put('/settings', [
            'portal_name' => 'Example & Co',

            'logo' => UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::LOGO_PNG, true)),
        ])->assertRedirect('/settings');

        $settings = PortalSetting::current();
        $this->assertSame('Example & Co', $settings->portal_name);
        Storage::disk('local')->assertExists($settings->logo_path);
        $favicon = route('branding.logo', ['v' => hash('sha256', $settings->logo_path)]);
        $this->get('/settings')->assertOk()->assertSee('Example &amp; Co', false)
            ->assertSee('<link rel="icon" href="'.$favicon.'">', false);
        $this->get($favicon)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');

        auth('web')->logout();
        $this->get('/login')->assertOk()->assertSee('<link rel="icon" href="'.$favicon.'">', false);
    }

    public function test_logo_can_be_replaced_and_removed(): void
    {
        $this->put('/settings', [
            'portal_name' => 'Example',
            'logo' => UploadedFile::fake()->createWithContent('first.png', base64_decode(self::LOGO_PNG, true)),
        ])->assertRedirect();
        $first = PortalSetting::current()->logo_path;
        $firstFavicon = route('branding.logo', ['v' => hash('sha256', $first)]);
        $this->get('/settings')->assertOk()->assertSee('<link rel="icon" href="'.$firstFavicon.'">', false);

        $this->put('/settings', [
            'portal_name' => 'Example',
            'logo' => UploadedFile::fake()->createWithContent('second.png', base64_decode(self::LOGO_PNG, true)),
        ])->assertRedirect();
        $second = PortalSetting::current()->logo_path;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);
        $secondFavicon = route('branding.logo', ['v' => hash('sha256', $second)]);
        $this->get('/settings')->assertOk()
            ->assertSee('<link rel="icon" href="'.$secondFavicon.'">', false)
            ->assertDontSee('<link rel="icon" href="'.$firstFavicon.'">', false);

        $this->put('/settings', [
            'portal_name' => 'Example', 'remove_logo' => '1',
        ])->assertRedirect();
        $this->assertNull(PortalSetting::current()->logo_path);
        Storage::disk('local')->assertMissing($second);
        $this->get('/branding/logo')->assertNotFound();
        $this->get('/settings')->assertOk()
            ->assertSee('<link rel="icon" href="'.asset('favicon.ico').'">', false)
            ->assertDontSee('<link rel="icon" href="'.$secondFavicon.'">', false);
    }

    public function test_optional_support_contacts_can_be_saved_independently_and_cleared(): void
    {
        foreach ([
            ['support_email' => 'help@example.test', 'support_url' => ''],
            ['support_email' => '', 'support_url' => 'https://support.example.test/help'],
            ['support_email' => 'help@example.test', 'support_url' => 'https://support.example.test/help'],
            ['support_email' => '', 'support_url' => ''],
        ] as $contacts) {
            $this->put('/settings', $contacts + ['portal_name' => 'Example'])
                ->assertRedirect('/settings')->assertSessionHasNoErrors();
            $settings = PortalSetting::current();
            $this->assertSame($contacts['support_email'] ?: null, $settings->support_email);
            $this->assertSame($contacts['support_url'] ?: null, $settings->support_url);
        }
    }

    public function test_invalid_support_email_and_non_web_support_links_are_rejected_without_changing_settings(): void
    {
        PortalSetting::create(['id' => 1, 'portal_name' => 'Example', 'support_email' => 'help@example.test']);
        foreach (['javascript:alert(1)', 'data:text/html,help', 'ftp://example.test/help', 'not a link'] as $url) {
            $this->put('/settings', [
                'portal_name' => 'Example', 'support_email' => 'not an email', 'support_url' => $url,
            ])->assertSessionHasErrors(['support_email', 'support_url']);
            $this->assertSame('help@example.test', PortalSetting::current()->support_email);
            $this->assertNull(PortalSetting::current()->support_url);
        }
    }

    public function test_legacy_branding_updates_do_not_clear_support_contacts(): void
    {
        PortalSetting::create(['id' => 1, 'portal_name' => 'Example',
            'support_email' => 'help@example.test', 'support_url' => 'https://support.example.test']);
        $this->put('/settings', ['portal_name' => 'New name'])->assertSessionHasNoErrors();
        $this->get('/settings')->assertOk()->assertSee('help@example.test')->assertSee('https://support.example.test');
    }

    public function test_invalid_branding_and_unsafe_logo_are_rejected(): void
    {
        $this->put('/settings', [
            'portal_name' => '',
            'logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
        ])->assertSessionHasErrors(['portal_name', 'logo']);
        $this->assertDatabaseCount('portal_settings', 0);
    }

    public function test_settings_and_logo_are_restricted_to_local_access(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->get('/settings')->assertForbidden();
        $this->put('/settings', [])->assertForbidden();
        $this->get('/branding/logo')->assertForbidden();
    }

    public function test_settings_sections_and_integration_aliases_show_the_correct_active_tab(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach ([
            '/settings' => ['settings.edit', 'name="portal_name"', 'name="organizations_enabled"'],
            '/settings/features' => ['settings.features', 'name="organizations_enabled"', 'name="portal_name"'],
            '/settings/integrations' => ['settings.integrations', 'Cloudflare', 'name="portal_name"'],
            '/settings/integrations/cloudflare' => ['settings.integrations', 'name="account_id"', 'name="portal_name"'],
            '/integrations' => ['settings.integrations', 'Cloudflare', 'name="portal_name"'],
            '/integrations/cloudflare' => ['settings.integrations', 'name="account_id"', 'name="portal_name"'],
            '/cloudflare' => ['settings.integrations', 'name="type"', 'name="portal_name"'],
        ] as $url => [$activeRoute, $visible, $absent]) {
            $this->get($url)->assertOk()
                ->assertSee('href="'.route($activeRoute).'"  aria-current="page"', false)
                ->assertSee($visible, false)->assertDontSee($absent, false);
        }
    }

    public function test_settings_validation_returns_to_the_corresponding_section(): void
    {
        $this->from('/settings/features')->put('/settings/features', [
            'organizations_enabled' => 'invalid',
        ])->assertRedirect('/settings/features')->assertSessionHasErrors('organizations_enabled');
        $this->get('/settings/features')->assertOk()->assertSee('name="organizations_enabled"', false);

        $this->from('/settings/features')->put('/settings', [
            'portal_name' => '',
        ])->assertRedirect('/settings')->assertSessionHasErrors('portal_name');
        $this->putJson('/settings/features', ['organizations_enabled' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('organizations_enabled');
    }

    public function test_integration_validation_returns_to_the_settings_integration_page(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->from('/settings/integrations/cloudflare')
            ->put('/integrations/cloudflare', ['service' => 'invalid'])
            ->assertRedirect('/settings/integrations/cloudflare')->assertSessionHasErrors('service');
    }

    public function test_cloudflare_operational_errors_are_collected_in_the_page_notice(): void
    {
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:7', 'account_id' => str_repeat('a', 32),
            'zone_id' => str_repeat('b', 32), 'name' => 'aeris-test',
            'state' => 'uncertain', 'error' => 'Tunnel failure',
        ]);
        $deployment->routes()->create([
            'hostname' => 'site.example.test', 'origin' => 'http://localhost:8080',
            'state' => 'failed', 'error' => 'Route failure',
        ]);

        $response = $this->withSession(['auth.password_confirmed_at' => time()])
            ->get('/settings/integrations/cloudflare')->assertOk()
            ->assertDontSee('x-text="connectionError"', false)
            ->assertDontSee('x-for="(check, service) in connectionChecks"', false)
            ->assertDontSee('Check for created tunnel')
            ->assertSee('Worker tunnel status');

        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, 'data-page-notices'));
        preg_match('/<script type="application\/json" data-notice-source="cloudflare">(.*?)<\/script>/s', $html, $match);
        $messages = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)['messages'];
        $this->assertCount(4, $messages);
        $this->assertStringContainsString('worker:7', $messages[0]);
        $this->assertStringContainsString('Tunnel failure', $messages[1]);
        $this->assertStringContainsString('site.example.test', $messages[2]);
        $this->assertStringContainsString('Route failure', $messages[3]);
    }

    public function test_cloudflare_status_failure_uses_the_global_page_notice(): void
    {
        $status = Mockery::mock(CloudflareStatus::class);
        $status->shouldReceive('hostname')->once()->andThrow(new RuntimeException('Status check failed'));
        $this->app->instance(CloudflareStatus::class, $status);
        $response = $this->withSession(['auth.password_confirmed_at' => time()])
            ->post('/cloudflare/check', [
                'type' => 'hostname', 'id' => '12345678-1234-1234-1234-123456789abc',
            ])->assertOk()->assertSee('Status check failed')
            ->assertDontSee('<p class="notice error" role="alert">Status check failed</p>', false);
        $this->assertSame(1, substr_count($response->getContent(), 'data-page-notices'));
    }

    public function test_settings_integration_routes_preserve_confirmation_and_role_gates(): void
    {
        $this->get('/settings/features')->assertOk();
        $this->get('/settings/integrations')->assertRedirect('/confirm-password');
        $this->get('/settings/integrations/cloudflare')->assertRedirect('/confirm-password');
        $this->get('/integrations')->assertRedirect('/confirm-password');

        auth('web')->user()->update(['role' => PortalRole::ViewOnly]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach (['/settings', '/settings/features', '/settings/integrations', '/integrations'] as $url) {
            $this->get($url)->assertForbidden();
        }
    }
}
