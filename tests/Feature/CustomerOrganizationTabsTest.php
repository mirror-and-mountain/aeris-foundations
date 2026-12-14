<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalSshKey;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CustomerOrganizationTabsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Enable the customer portal and isolate outgoing requests.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true, 'aeris.organizations_enabled' => true]);
        $setting = PortalSetting::current();
        $setting->id = 1;
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
        Http::preventStrayRequests();
    }

    /**
     * Organization tabs restrict sites and owner-only controls.
     *
     * @return void
     */
    public function test_tabs_scope_sites_and_owner_controls(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $allowed = $org->sites()->create(['title' => 'Visible site', 'slug' => 'visible']);
        $hidden = $org->sites()->create(['title' => 'Hidden site', 'slug' => 'hidden']);
        $owner = $this->customer('owner@example.test');
        $ownerMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $admin = $this->customer('admin@example.test');
        $adminMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $adminMembership->sites()->attach($allowed);
        $this->signIn($admin);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertSee('Visible site')->assertDontSee('Hidden site')
            ->assertSee(route('customer.sites.show', [$org->id, $allowed->id]))->assertDontSee(route('organizations.sites.show', [$org->id, $allowed->id]))
            ->assertDontSee(route('customer.organizations.users', $org->id))->assertSee(route('customer.alerts.show', $org->id));
        $this->get(route('customer.organizations.users', $org->id))->assertForbidden();
        $this->get(route('customer.organizations.settings', $org->id))->assertForbidden();
        $this->put(route('customer.organizations.ssh.update', $org->id), ['allow_customer_ssh' => '1'])->assertForbidden();
        $this->assertFalse((bool) $org->fresh()->allow_customer_ssh);
        $this->signIn($owner);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertSee('Hidden site')->assertDontSee('Invite customer');
        $this->get(route('customer.organizations.users', $org->id))->assertOk()->assertSee('Invite customer')
            ->assertDontSee('form="member-'.$ownerMembership->id.'"', false)
            ->assertDontSee(route('customer.members.destroy', [$org->id, $ownerMembership->id]));
        $this->get(route('customer.organizations.settings', $org->id))->assertOk()->assertSee('Customer SSH access')
            ->assertSee(route('customer.organizations.mfa.update', $org->id))
            ->assertSee('name="require_customer_mfa"', false)->assertSee('name="current_password"', false);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->get(route('customer.organizations.users', $other->id))->assertNotFound();
    }

    /**
     * Show authorized alert navigation and mark canonical and legacy tabs current.
     *
     * @return void
     */
    public function test_navigation_shows_alerts_to_authorized_roles_and_marks_tabs_current(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        $member = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        foreach (['customer.', 'customer.legacy.'] as $prefix) {
            foreach (['organizations.show', 'organizations.requests', 'organizations.users', 'organizations.settings', 'alerts.show'] as $name) {
                $response = $this->get(route($prefix.$name, $org->id))->assertOk();
                $this->assertMatchesRegularExpression('/href="'.preg_quote(route('customer.'.$name, $org->id), '/').'"\\s+aria-current="page"/', $response->getContent());
            }
        }
        $member->update(['role' => 'reader']);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()
            ->assertDontSee(route('customer.alerts.show', $org->id));
        $this->get(route('customer.organizations.requests', $org->id))->assertForbidden();
        $this->get(route('customer.legacy.organizations.requests', $org->id))->assertForbidden();
    }

    /**
     * Requests and checkout recovery stay on an owner-only page across plan modes.
     *
     * @return void
     */
    public function test_request_page_preserves_forms_history_and_checkout_recovery(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $plan = PortalPlan::create(['name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);
        $record = PortalSiteRequest::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'portal_plan_id' => $plan->id,
            'title' => 'Requested site', 'slug' => 'requested-site', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly']]);
        $purchase = PortalPurchase::create(['organization_id' => $org->id, 'portal_site_request_id' => $record->id,
            'reference' => str_repeat('a', 32), 'hold_id' => str_repeat('b', 32), 'hold_environments' => [],
            'state' => 'checkout', 'checkout_expires_at' => now()->addHour()]);
        $this->signIn($owner);
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], ['settings' => ['plan_mode' => 'request']]);
        $page = route('customer.organizations.requests', $org->id);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertSee($page)
            ->assertDontSee('Requested site')->assertDontSee('Resume checkout for')->assertDontSee('name="plan"', false);
        $this->get($page)->assertOk()->assertSee('Requested site')->assertSee(route('customer.requests.store', $org->id))
            ->assertSee(route('customer.checkout.show', [$org->id, $purchase->id]))->assertSee(route('customer.checkout.cancel', [$org->id, $purchase->id]));
        foreach (['returned', 'cancelled'] as $checkout) {
            $this->get(route('customer.organizations.show', ['organization' => $org->id, 'checkout' => $checkout]))
                ->assertRedirect(route('customer.organizations.requests', ['organization' => $org->id, 'checkout' => $checkout]));
        }
        FeatureConfiguration::where('feature', 'aeris.customer-portals')->where('scope_key', 'operator')->firstOrFail()->update(['settings' => ['plan_mode' => 'purchase']]);
        $this->get($page)->assertOk()->assertSee(route('customer.checkout.store', $org->id))->assertSee('name="password"', false);
    }

    /**
     * The shared site table preserves customer scope and operator-only operation links.
     *
     * @return void
     */
    public function test_shared_site_table_uses_customer_and_operator_links(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $site = $org->sites()->create(['title' => 'Visible site', 'slug' => 'visible']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'visible', 'status' => 'ready']);
        $environment->forceFill(['worker_action_pending' => 'cleanup:visible'])->saveOrFail();
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        $customerUrl = route('customer.sites.show', [$org->id, $site->id]);
        $operatorUrl = route('organizations.sites.show', [$org->id, $site->id]);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()
            ->assertSee('href="'.$customerUrl.'"', false)->assertDontSee($operatorUrl)
            ->assertDontSee('#environment-'.$environment->id)->assertDontSee('#operation-review');
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('organizations.show', $org->id))->assertOk()
            ->assertSee('href="'.$operatorUrl.'#environment-'.$environment->id.'"', false)
            ->assertSee('href="'.$operatorUrl.'#operation-review"', false);
    }

    /**
     * Self role changes remain forbidden with another owner.
     *
     * @return void
     */
    public function test_self_role_change_is_rejected_even_with_another_owner(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        $member = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $other = $this->customer('other@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $other->id, 'role' => 'owner']);
        $this->signIn($owner);
        $this->get(route('customer.organizations.users', $org->id))->assertOk()->assertSee(route('customer.members.destroy', [$org->id, $member->id]));
        $this->patch(route('customer.members.update', [$org->id, $member->id]), ['role' => 'reader'])->assertSessionHasErrors('role');
        $this->assertSame('owner', $member->fresh()->role);
        $this->delete(route('customer.members.destroy', [$org->id, $member->id]))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('portal_memberships', ['id' => $member->id]);
        $this->signIn($other);
        $remaining = $other->memberships()->firstOrFail();
        $this->delete(route('customer.members.destroy', [$org->id, $remaining->id]))->assertSessionHasErrors('role');
    }

    /**
     * Failed SSH policy revocations remain pending and can be retried.
     *
     * @return void
     */
    public function test_policy_revocation_is_pending_on_failure_and_can_retry_without_customer_keys(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $org->forceFill(['allow_customer_ssh' => true])->saveOrFail();
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $site = $org->sites()->create(['title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'site', 'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready']);
        PortalSshKey::create(['site_environment_id' => $environment->id, 'portal_user_id' => $owner->id, 'public_keys' => ['ssh-ed25519 AAAA customer']]);
        $this->signIn($owner);
        $this->put(route('customer.organizations.ssh.update', $org->id), ['allow_customer_ssh' => 'invalid'])->assertSessionHasErrors('allow_customer_ssh');
        $this->assertTrue((bool) $org->fresh()->allow_customer_ssh);
        $fail = true;
        Http::fake(function () use (&$fail) {
            return $fail ? Http::response([], 500) : Http::response(['available' => true, 'enabled' => false, 'port' => 0, 'username' => 'www-data', 'path' => '/var/www/html/public', 'host_key' => '', 'hostname' => 'ssh.example.test', 'unavailable_reason' => null, 'fingerprints' => [], 'idle_timeout_seconds' => 1800, 'idle_warning_seconds' => 300, 'idle_warning' => false, 'idle_expires_at' => null]);
        });
        $this->put(route('customer.organizations.ssh.update', $org->id), ['allow_customer_ssh' => '0'])->assertSessionHasErrors('ssh');
        $this->assertFalse((bool) $org->fresh()->allow_customer_ssh);
        $this->assertTrue($environment->fresh()->ssh_reconcile_pending);
        $this->assertSame([], app(CustomerSsh::class)->aggregate($environment->fresh('site.organization')));
        $fail = false;
        app(CustomerSsh::class)->retryPending();
        $this->assertFalse($environment->fresh()->ssh_reconcile_pending);
        $this->put(route('customer.organizations.ssh.update', $org->id), ['allow_customer_ssh' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $org->fresh()->allow_customer_ssh);
    }

    /**
     * Create a verified customer.
     *
     * @param  string  $email  Customer email.
     * @return PortalUser Created customer.
     */
    private function customer(string $email): PortalUser
    {
        $user = PortalUser::create(['name' => $email, 'email' => $email, 'password' => 'customer-password']);
        $user->forceFill(['email_verified_at' => now()])->saveOrFail();

        return $user;
    }

    /**
     * Authenticate a customer with a valid password-version session.
     *
     * @param  PortalUser  $user  Customer to sign in.
     * @return void
     */
    private function signIn(PortalUser $user): void
    {
        $this->actingAs($user, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $user->password, config('app.key'))]);
    }
}
