<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Services\CloudflareStatus;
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
        $this->get('/management/settings')->assertOk()->assertSee('Aeris')->assertSee('Forest');
        $this->assertDatabaseCount('portal_settings', 0);
        $this->get('/branding/logo')->assertNotFound();
    }

    public function test_local_creation_can_be_disabled_without_disabling_user_sign_in_or_organizations(): void
    {
        Http::fake();
        $this->put('/management/settings/features', [
            'organizations_enabled' => 'enabled',
            'users_enabled' => 'enabled',
            'local_site_creation_enabled' => 'disabled',
        ])->assertRedirect('/management/settings/features')->assertSessionHasNoErrors();

        $this->get('/management/settings/features')->assertOk()->assertSee('User sign-in')
            ->assertDontSee('Experimental user sign-in')
            ->assertDontSee('href="'.route('sites.local').'"', false);
        $this->get('/management')->assertOk()->assertDontSee('Manage local sites');
        $this->get('/management/organizations')->assertOk();
        $this->get('/login')->assertOk();
        $this->get('/management/sites/create')->assertNotFound();
        $this->post('/management/sites', [])->assertNotFound();
        Http::assertNothingSent();
        $this->assertDatabaseCount('sites', 0);
    }

    public function test_local_creation_override_can_be_reset_and_omitted_legacy_feature_updates_preserve_it(): void
    {
        config(['aeris.local_site_creation_enabled' => false]);
        $this->put('/management/settings/features', [
            'organizations_enabled' => 'default', 'local_site_creation_enabled' => 'enabled',
        ])->assertSessionHasNoErrors();
        $this->get('/management/sites/create')->assertOk();

        $this->put('/management/settings/features', ['organizations_enabled' => 'enabled'])->assertSessionHasNoErrors();
        $this->get('/management/sites/create')->assertOk();
        $this->put('/management/settings/features', [
            'organizations_enabled' => 'enabled', 'local_site_creation_enabled' => 'default',
        ])->assertSessionHasNoErrors();
        $this->get('/management/sites/create')->assertNotFound();
        $this->assertNull(PortalSetting::current()->local_site_creation_enabled);
    }

    public function test_branding_and_uploaded_logo_are_saved_and_displayed(): void
    {
        $this->put('/management/settings', [
            'portal_name' => 'Example & Co',
            'palette' => 'ocean',
            'logo' => UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::LOGO_PNG, true)),
        ])->assertRedirect('/management/settings');

        $settings = PortalSetting::current();
        $this->assertSame('Example & Co', $settings->portal_name);
        $this->assertSame('ocean', $settings->palette);
        Storage::disk('local')->assertExists($settings->logo_path);
        $this->get('/management/settings')->assertOk()->assertSee('Example &amp; Co', false)->assertSee('theme-ocean', false)->assertSee('/branding/logo', false);
        $this->get('/branding/logo')->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_logo_can_be_replaced_and_removed(): void
    {
        $this->put('/management/settings', [
            'portal_name' => 'Example', 'palette' => 'forest',
            'logo' => UploadedFile::fake()->createWithContent('first.png', base64_decode(self::LOGO_PNG, true)),
        ])->assertRedirect();
        $first = PortalSetting::current()->logo_path;

        $this->put('/management/settings', [
            'portal_name' => 'Example', 'palette' => 'plum',
            'logo' => UploadedFile::fake()->createWithContent('second.png', base64_decode(self::LOGO_PNG, true)),
        ])->assertRedirect();
        $second = PortalSetting::current()->logo_path;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        $this->put('/management/settings', [
            'portal_name' => 'Example', 'palette' => 'slate', 'remove_logo' => '1',
        ])->assertRedirect();
        $this->assertNull(PortalSetting::current()->logo_path);
        Storage::disk('local')->assertMissing($second);
        $this->get('/branding/logo')->assertNotFound();
    }

    public function test_optional_support_contacts_can_be_saved_independently_and_cleared(): void
    {
        foreach ([
            ['support_email' => 'help@example.test', 'support_url' => ''],
            ['support_email' => '', 'support_url' => 'https://support.example.test/help'],
            ['support_email' => 'help@example.test', 'support_url' => 'https://support.example.test/help'],
            ['support_email' => '', 'support_url' => ''],
        ] as $contacts) {
            $this->put('/management/settings', $contacts + ['portal_name' => 'Example', 'palette' => 'forest'])
                ->assertRedirect('/management/settings')->assertSessionHasNoErrors();
            $settings = PortalSetting::current();
            $this->assertSame($contacts['support_email'] ?: null, $settings->support_email);
            $this->assertSame($contacts['support_url'] ?: null, $settings->support_url);
        }
    }

    public function test_invalid_support_email_and_non_web_support_links_are_rejected_without_changing_settings(): void
    {
        PortalSetting::create(['id' => 1, 'portal_name' => 'Example', 'palette' => 'forest', 'support_email' => 'help@example.test']);
        foreach (['javascript:alert(1)', 'data:text/html,help', 'ftp://example.test/help', 'not a link'] as $url) {
            $this->put('/management/settings', [
                'portal_name' => 'Example', 'palette' => 'forest', 'support_email' => 'not an email', 'support_url' => $url,
            ])->assertSessionHasErrors(['support_email', 'support_url']);
            $this->assertSame('help@example.test', PortalSetting::current()->support_email);
            $this->assertNull(PortalSetting::current()->support_url);
        }
    }

    public function test_legacy_branding_updates_do_not_clear_support_contacts(): void
    {
        PortalSetting::create(['id' => 1, 'portal_name' => 'Example', 'palette' => 'forest',
            'support_email' => 'help@example.test', 'support_url' => 'https://support.example.test']);
        $this->put('/management/settings', ['portal_name' => 'New name', 'palette' => 'ocean'])->assertSessionHasNoErrors();
        $this->get('/management/settings')->assertOk()->assertSee('help@example.test')->assertSee('https://support.example.test');
    }

    public function test_invalid_branding_and_unsafe_logo_are_rejected(): void
    {
        $this->put('/management/settings', [
            'portal_name' => '', 'palette' => 'unknown',
            'logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
        ])->assertSessionHasErrors(['portal_name', 'palette', 'logo']);
        $this->assertDatabaseCount('portal_settings', 0);
    }

    public function test_settings_and_logo_are_restricted_to_local_access(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->get('/management/settings')->assertForbidden();
        $this->put('/management/settings', [])->assertForbidden();
        $this->get('/branding/logo')->assertForbidden();
    }

    public function test_settings_sections_and_integration_aliases_show_the_correct_active_tab(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach ([
            '/management/settings' => ['settings.edit', 'name="portal_name"', 'name="organizations_enabled"'],
            '/management/settings/features' => ['settings.features', 'name="organizations_enabled"', 'name="portal_name"'],
            '/management/settings/integrations' => ['settings.integrations', 'Cloudflare', 'name="portal_name"'],
            '/management/settings/integrations/cloudflare' => ['settings.integrations', 'name="account_id"', 'name="portal_name"'],
            '/management/integrations' => ['settings.integrations', 'Cloudflare', 'name="portal_name"'],
            '/management/integrations/cloudflare' => ['settings.integrations', 'name="account_id"', 'name="portal_name"'],
            '/management/cloudflare' => ['settings.integrations', 'name="type"', 'name="portal_name"'],
        ] as $url => [$activeRoute, $visible, $absent]) {
            $this->get($url)->assertOk()
                ->assertSee('href="'.route($activeRoute).'"  aria-current="page"', false)
                ->assertSee($visible, false)->assertDontSee($absent, false);
        }
    }

    public function test_settings_validation_returns_to_the_corresponding_section(): void
    {
        $this->from('/management/settings/features')->put('/management/settings/features', [
            'organizations_enabled' => 'invalid',
        ])->assertRedirect('/management/settings/features')->assertSessionHasErrors('organizations_enabled');
        $this->get('/management/settings/features')->assertOk()->assertSee('name="organizations_enabled"', false);

        $this->from('/management/settings/features')->put('/management/settings', [
            'portal_name' => '', 'palette' => 'forest',
        ])->assertRedirect('/management/settings')->assertSessionHasErrors('portal_name');
        $this->putJson('/management/settings/features', ['organizations_enabled' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('organizations_enabled');
    }

    public function test_integration_validation_returns_to_the_settings_integration_page(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->from('/management/settings/integrations/cloudflare')
            ->put('/management/integrations/cloudflare', ['service' => 'invalid'])
            ->assertRedirect('/management/settings/integrations/cloudflare')->assertSessionHasErrors('service');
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
            ->get('/management/settings/integrations/cloudflare')->assertOk()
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
            ->post('/management/cloudflare/check', [
                'type' => 'hostname', 'id' => '12345678-1234-1234-1234-123456789abc',
            ])->assertOk()->assertSee('Status check failed')
            ->assertDontSee('<p class="notice error" role="alert">Status check failed</p>', false);
        $this->assertSame(1, substr_count($response->getContent(), 'data-page-notices'));
    }

    public function test_settings_integration_routes_preserve_confirmation_and_role_gates(): void
    {
        $this->get('/management/settings/features')->assertOk();
        $this->get('/management/settings/integrations')->assertRedirect('/management/confirm-password');
        $this->get('/management/settings/integrations/cloudflare')->assertRedirect('/management/confirm-password');
        $this->get('/management/integrations')->assertRedirect('/management/confirm-password');

        auth('management')->user()->update(['role' => PortalRole::ViewOnly]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach (['/management/settings', '/management/settings/features', '/management/settings/integrations', '/management/integrations'] as $url) {
            $this->get($url)->assertForbidden();
        }
    }
}
