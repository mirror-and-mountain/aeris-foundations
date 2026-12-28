<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEditorAccess;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\TestCase;

class CustomerSshTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Customer and operator keys are combined; revocation failures remain visible and retryable.
     *
     * @return void
     */
    public function test_customer_keys_are_scoped_and_failed_revocations_retry(): void
    {
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $setting = PortalSetting::current();
        $setting->id = 1;
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $org->forceFill(['allow_customer_ssh' => true])->saveOrFail();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready']);
        $customer = PortalUser::create(['name' => 'Customer', 'email' => 'customer@example.test', 'password' => 'customer-password']);
        $customer->forceFill(['email_verified_at' => now()])->saveOrFail();
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'site_admin']);
        $membership->sites()->attach($site);
        $other = PortalUser::create(['name' => 'Reader', 'email' => 'reader@example.test', 'password' => 'customer-password']);
        $other->forceFill(['email_verified_at' => now()])->saveOrFail();
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $other->id, 'role' => 'reader']);
        $this->mock(CloudflareEditorAccess::class, function ($mock): void {
            $mock->shouldReceive('enabled')->andReturn(true);
            $mock->shouldReceive('ssh')->andReturn('ssh.example.test');
        });
        $enabled = false;
        $fail = false;
        $available = true;
        $applied = [];
        Http::fake(function (ClientRequest $request) use (&$enabled, &$fail, &$available, &$applied) {
            if ($fail) {
                return Http::response([], 500);
            }
            if ($request->method() === 'PUT') {
                $enabled = true;
                $applied = $request['public_keys'];
            } elseif ($request->method() === 'DELETE') {
                $enabled = false;
                $applied = [];
            }

            return Http::response(['available' => $available, 'enabled' => $enabled, 'port' => $enabled ? 2222 : 0,
                'username' => 'www-data', 'path' => '/var/www/html/public', 'host_key' => $enabled ? 'ssh-ed25519 AAAA' : '',
                'hostname' => 'ssh.example.test', 'unavailable_reason' => $available ? null : 'Configure an externally reachable SSH bind address and public host.', 'fingerprints' => [],
                'idle_timeout_seconds' => 1800, 'idle_warning_seconds' => 300, 'idle_warning' => false, 'idle_expires_at' => null]);
        });
        $ssh = app(CustomerSsh::class);
        $ssh->save($environment, ['ssh-ed25519 AAAA operator']);
        $this->assertTrue($ssh->reconcile($environment->id, true));
        $this->actingAs($other, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $other->password, config('app.key'))]);
        $url = "/customer/organizations/{$org->id}/sites/{$site->id}/environments/{$environment->id}/ssh";
        $this->put($url, ['public_keys' => 'ssh-ed25519 BBBB reader'])->assertForbidden();
        $this->actingAs($customer, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $customer->password, config('app.key'))]);
        $organizationUrl = route('customer.organizations.show', $org->id);
        $siteUrl = route('customer.sites.show', [$org->id, $site->id]);
        $breadcrumb = '<nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.$organizationUrl.'">Alpha</a> / <a href="'.$organizationUrl.'">Sites</a> / <a href="'.$siteUrl.'">Example</a> / <span aria-current="page">';
        $this->get($url)->assertOk()->assertSee($breadcrumb.'SSH access</span></nav>', false);
        $available = false;
        $this->get($url)->assertOk()->assertSee('Configure an externally reachable SSH bind address and public host.')
            ->assertSee('Organization permission alone does not configure the worker.')
            ->assertSee('Contact your hosting provider')->assertDontSee('aeris configure');
        $available = true;
        $this->get("/customer/organizations/{$org->id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators/create")
            ->assertOk()->assertSee($breadcrumb.'Add WordPress administrator</span></nav>', false);
        $this->put($url, ['public_keys' => 'ssh-ed25519 CCCC customer'])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['ssh-ed25519 AAAA operator', 'ssh-ed25519 CCCC customer'], $applied);
        $fail = true;
        $this->put($url, ['public_keys' => ''])->assertSessionHasErrors('ssh');
        $this->assertTrue($environment->fresh()->ssh_reconcile_pending);
        $this->assertStringContainsString('may still be active', $environment->fresh()->ssh_reconcile_error);
        $fail = false;
        $this->travel(6)->minutes();
        $ssh->retryPending();
        $this->assertFalse($environment->fresh()->ssh_reconcile_pending);
        $this->assertSame(['ssh-ed25519 AAAA operator'], $applied);
        $this->put($url, ['public_keys' => 'ssh-ed25519 CCCC customer'])->assertSessionHasNoErrors();
        $ownerMembership = PortalMembership::where('portal_user_id', $other->id)->firstOrFail();
        $ownerMembership->update(['role' => 'owner']);
        $this->actingAs($other, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $other->password, config('app.key'))]);
        $fail = true;
        $this->patch("/customer/organizations/{$org->id}/members/{$membership->id}", ['role' => 'reader'])->assertSessionHasErrors('ssh');
        $this->assertSame('reader', $membership->fresh()->role);
        $this->assertTrue($environment->fresh()->ssh_reconcile_pending);
        $fail = false;
        $this->travel(6)->minutes();
        $ssh->retryPending();
        $this->assertSame(['ssh-ed25519 AAAA operator'], $applied);
        $this->actingAs($customer, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $customer->password, config('app.key'))]);
        $this->put($url, ['public_keys' => 'ssh-ed25519 CCCC customer'])->assertForbidden();
    }

    /**
     * Customers manage their own keys on any environment only when the organization allows SSH.
     *
     * @return void
     */
    public function test_customer_can_manage_own_ssh_keys_on_staging_only_when_policy_allows(): void
    {
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $setting = PortalSetting::current();
        $setting->id = 1;
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $staging = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready']);
        $customer = PortalUser::create(['name' => 'Customer', 'email' => 'customer@example.test', 'password' => 'customer-password']);
        $customer->forceFill(['email_verified_at' => now()])->saveOrFail();
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->mock(CloudflareEditorAccess::class, function ($mock): void {
            $mock->shouldReceive('enabled')->andReturn(true);
            $mock->shouldReceive('ssh')->andReturn('ssh.example.test');
        });
        $enabled = false;
        $applied = [];
        Http::fake(function (ClientRequest $request) use (&$enabled, &$applied) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'environment_ssh_supported' => true]);
            }
            if ($request->method() === 'PUT') {
                $enabled = true;
                $applied = $request['public_keys'];
            } elseif ($request->method() === 'DELETE') {
                $enabled = false;
            }

            return Http::response(['available' => true, 'enabled' => $enabled, 'port' => $enabled ? 2222 : 0,
                'username' => 'www-data', 'path' => '/var/www/html/public', 'host_key' => $enabled ? 'ssh-ed25519 AAAA' : '',
                'hostname' => 'ssh.example.test', 'unavailable_reason' => null, 'fingerprints' => [],
                'idle_timeout_seconds' => 1800, 'idle_warning_seconds' => 300, 'idle_warning' => false, 'idle_expires_at' => null]);
        });
        $this->actingAs($customer, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $customer->password, config('app.key'))]);
        $url = "/customer/organizations/{$org->id}/sites/{$site->id}/environments/{$staging->id}/ssh";
        $this->get($url)->assertForbidden();
        $this->put($url, ['public_keys' => 'ssh-ed25519 CCCC customer'])->assertForbidden();
        $org->forceFill(['allow_customer_ssh' => true])->saveOrFail();
        $this->get($url)->assertOk()->assertSee('Save my SSH keys');
        $this->put($url, ['public_keys' => 'ssh-ed25519 CCCC customer'])->assertSessionHasNoErrors();
        $this->assertSame(['ssh-ed25519 CCCC customer'], $applied);
        $this->assertNull($staging->fresh()->ssh_public_keys);
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertFalse($enabled);
    }
}
