<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CloudflareStatusTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'services.cloudflare.token' => 'test-cloudflare-token',
            'services.cloudflare.zone_id' => str_repeat('a', 32),
            'services.cloudflare.account_id' => str_repeat('b', 32),
        ]);
        Http::preventStrayRequests();
        $this->signInManager();
    }

    public function test_management_user_can_check_a_saas_hostname_without_implying_it_is_ready(): void
    {
        Http::fake(['api.cloudflare.com/*' => Http::response([
            'success' => true, 'result' => [
                'id' => '11111111-1111-4111-8111-111111111111', 'hostname' => 'user.example.test',
                'status' => 'active', 'ssl' => ['status' => 'pending_validation'],
            ],
        ])]);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->post('/management/cloudflare/check', ['type' => 'hostname', 'id' => '11111111-1111-4111-8111-111111111111'])
            ->assertOk()->assertSee('user.example.test')->assertSee('pending_validation')->assertSee('do not prove');
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('a', 32).'/custom_hostnames/11111111-1111-4111-8111-111111111111'
            && $request->hasHeader('Authorization', 'Bearer test-cloudflare-token'));
    }

    public function test_tunnel_status_and_api_failures_do_not_expose_secrets(): void
    {
        Http::fakeSequence()
            ->push(['success' => true, 'result' => ['id' => '22222222-2222-4222-8222-222222222222', 'name' => 'Worker tunnel', 'status' => 'healthy', 'token' => 'hidden-tunnel-secret']])
            ->push(['success' => false, 'errors' => [['message' => 'sensitive server output']]], 403);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $data = ['type' => 'tunnel', 'id' => '22222222-2222-4222-8222-222222222222'];
        $this->post('/management/cloudflare/check', $data)->assertOk()->assertSee('Worker tunnel')
            ->assertSee('healthy')->assertDontSee('hidden-tunnel-secret')->assertDontSee('test-cloudflare-token');
        $this->post('/management/cloudflare/check', $data)->assertOk()->assertSee('Cloudflare could not return')
            ->assertDontSee('sensitive server output')->assertDontSee('test-cloudflare-token');
    }

    public function test_status_checks_require_local_management_authentication_and_password_confirmation(): void
    {
        $this->get('/management/cloudflare')->assertRedirect('/management/confirm-password');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/management/cloudflare')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        auth('management')->logout();
        $this->get('/management/cloudflare')->assertRedirect('/management/login');
        Http::assertNothingSent();
    }

    public function test_invalid_resource_id_and_missing_token_are_reported_without_api_calls(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/management/cloudflare/check', ['type' => 'hostname', 'id' => '../../test'])->assertSessionHasErrors('id');
        config(['services.cloudflare.token' => null]);
        $this->post('/management/cloudflare/check', ['type' => 'hostname', 'id' => '11111111-1111-4111-8111-111111111111'])
            ->assertOk()->assertSee('Configure a Cloudflare API token');
        Http::assertNothingSent();
    }
}
