<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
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
        ]);
    }

    public function test_settings_no_longer_show_a_nonfunctional_base_domain_preview(): void
    {
        $this->get('/management/settings')->assertOk()->assertDontSee('Hostname naming preview')
            ->assertDontSee('name="base_domain"', false);
    }

    public function test_hostname_generation_enforces_dns_labels_and_full_length_limit(): void
    {
        $service = app(EnvironmentHostnames::class);
        $this->assertSame('dev-user.mmtn.cloud', $service->forSite('user', 'development', 'mmtn.cloud'));
        $this->assertSame('stage-user.mmtn.cloud', $service->forSite('user', 'staging', 'mmtn.cloud'));
        $this->assertSame('user.mmtn.cloud', $service->forSite('user', 'production', 'mmtn.cloud'));
        $base = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', 13)]);
        $this->assertSame(253, strlen($service->forSite(str_repeat('s', 41), 'staging', $base)));
        try {
            $service->forSite(str_repeat('s', 42), 'staging', $base);
            $this->fail('A hostname exceeding 253 characters was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The generated hostname is too long.', $exception->getMessage());
        }
        try {
            $service->forSite(str_repeat('s', 58), 'staging', 'example.com');
            $this->fail('A generated DNS label exceeding 63 characters was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The generated hostname is too long.', $exception->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $service->forSite('site_with_underscores', 'development', 'mmtn.cloud');
    }
}
