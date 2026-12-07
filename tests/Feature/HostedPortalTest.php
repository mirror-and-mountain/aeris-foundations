<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class HostedPortalTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Configure an explicitly hosted portal without enabling the local gate.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        config([
            'aeris.access_mode' => 'hosted',
            'app.url' => 'https://portal.example.test',
            'app.debug' => false,
            'session.secure' => true,
            'session.http_only' => true,
            'aeris.trusted_proxies' => [],
            'services.aeris_worker.local_portal_enabled' => false,
        ]);
    }

    public function test_hosted_access_requires_the_canonical_https_origin_and_retains_authentication(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
        $this->get('https://portal.example.test/login')->assertOk();
        $this->get('https://portal.example.test/workers')->assertRedirect('https://portal.example.test/login');
        $this->get('http://portal.example.test/login')->assertForbidden();
        $this->get('https://other.example.test/login')->assertForbidden();
        $this->get('https://other.example.test/')->assertForbidden();
        $this->get('https://portal.example.test:8443/login')->assertForbidden();
        $this->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://portal.example.test/login')->assertForbidden();
    }

    public function test_only_configured_proxies_can_assert_https_and_forwarded_host_is_ignored(): void
    {
        config(['aeris.trusted_proxies' => ['192.0.2.10']]);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443', 'X-Forwarded-Host' => 'attacker.example.test'])
            ->get('http://portal.example.test/login')->assertOk()
            ->assertSee('action="https://portal.example.test/login"', false);
        $this->get('http://other.example.test/login')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])
            ->get('http://portal.example.test/login')->assertForbidden();
    }

    public function test_hosted_mode_fails_closed_for_insecure_configuration(): void
    {
        config(['session.secure' => false]);
        $this->get('https://portal.example.test/login')->assertStatus(500);
    }

    public function test_hosted_livewire_updates_still_require_management_authentication(): void
    {
        $this->postJson('https://portal.example.test/livewire/update', ['components' => []], ['X-Livewire' => 'true'])
            ->assertUnauthorized();
    }

    public function test_local_onboarding_api_remains_unavailable_in_hosted_mode_even_if_enabled(): void
    {
        config([
            'aeris.onboarding_api_enabled' => true,
            'aeris.onboarding_api_token' => str_repeat('a', 32),
            'aeris.organizations_enabled' => true,
            'aeris.users_enabled' => true,
        ]);
        $this->withToken(str_repeat('a', 32))
            ->postJson('https://portal.example.test/api/onboarding/organizations', [])
            ->assertNotFound();
        $this->getJson('https://portal.example.test/api/onboarding/organizations/status')->assertNotFound();
    }
}
