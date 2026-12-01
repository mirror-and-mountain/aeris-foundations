<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Services\EnvironmentHostnames;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class DomainSettingsTest extends TestCase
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
            'aeris.base_domain' => 'default.example',
        ]);
    }

    public function test_admin_can_save_preview_and_clear_a_base_domain(): void
    {
        $this->get('/management/settings')->assertOk()->assertSee('dev.example.default.example');
        $this->put('/management/settings/domain', ['base_domain' => ' MMTN.Cloud '])->assertRedirect('/management/settings');
        $this->assertSame('mmtn.cloud', PortalSetting::current()->base_domain);
        $this->get('/management/settings')->assertOk()
            ->assertSee('dev.example.mmtn.cloud')
            ->assertSee('stage.example.mmtn.cloud')
            ->assertSee('example.mmtn.cloud')
            ->assertSee('does not create DNS records');
        $this->put('/management/settings/domain', ['base_domain' => ''])->assertRedirect();
        $this->assertNull(PortalSetting::current()->base_domain);
        $this->get('/management/settings')->assertSee('dev.example.default.example');
    }

    public function test_invalid_domains_are_rejected_without_changing_other_settings(): void
    {
        $this->put('/management/settings', ['portal_name' => 'Example', 'palette' => 'plum'])->assertRedirect();
        foreach (['localhost', 'https://example.com', '*.example.com', 'bad_label.example', '-bad.example', 'example.com.', str_repeat('a', 64).'.example'] as $domain) {
            $this->put('/management/settings/domain', ['base_domain' => $domain])->assertSessionHasErrors('base_domain');
        }
        $this->assertNull(PortalSetting::current()->base_domain);
        $this->assertSame('Example', PortalSetting::current()->portal_name);
        $this->assertSame('plum', PortalSetting::current()->palette);
    }

    public function test_hostname_generation_enforces_dns_labels_and_full_length_limit(): void
    {
        $service = app(EnvironmentHostnames::class);
        $this->assertSame('dev.user.mmtn.cloud', $service->forSite('user', 'development', 'mmtn.cloud'));
        $this->assertSame('stage.user.mmtn.cloud', $service->forSite('user', 'staging', 'mmtn.cloud'));
        $this->assertSame('user.mmtn.cloud', $service->forSite('user', 'production', 'mmtn.cloud'));
        $base = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', 13)]);
        $this->assertSame(253, strlen($service->forSite(str_repeat('s', 41), 'staging', $base)));
        try {
            $service->forSite(str_repeat('s', 42), 'staging', $base);
            $this->fail('A hostname exceeding 253 characters was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The generated hostname is too long.', $exception->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $service->forSite('site_with_underscores', 'development', 'mmtn.cloud');
    }

    public function test_domain_setting_requires_management_authentication_and_mfa(): void
    {
        auth('management')->logout();
        $this->put('/management/settings/domain', ['base_domain' => 'mmtn.cloud'])->assertRedirect('/management/login');
        $this->assertNull(PortalSetting::current()->base_domain);
        $this->actingAs(PortalUser::firstOrFail(), 'management');
        config(['aeris.management_require_mfa' => true]);
        $this->put('/management/settings/domain', ['base_domain' => 'mmtn.cloud'])->assertRedirect('/management/security');
        $this->assertNull(PortalSetting::current()->base_domain);
    }
}
