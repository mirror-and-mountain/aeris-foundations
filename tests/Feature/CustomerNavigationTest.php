<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CustomerNavigationTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * The customer shell uses short canonical URLs without breaking existing links.
     *
     * @return void
     */
    public function test_customer_navigation_uses_the_shared_shell_and_short_routes(): void
    {
        $this->enableCustomers();
        $customer = $this->customer('owner@example.test');
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->signInCustomer($customer);

        $this->assertSame(url('/c'), route('customer.organizations.index'));
        foreach (['/c', '/customer'] as $path) {
            $this->get($path)->assertOk()
                ->assertSee('id="portal-sidebar"', false)
                ->assertSee('href="'.route('customer.requests.index').'"', false)
                ->assertSee('href="'.route('customer.invoices.index').'"', false)
                ->assertSee('href="'.route('customer.account.show').'"', false)
                ->assertSee('id="icon-account"', false);
        }
    }

    /**
     * Purchase mode hides global requests even when request history exists.
     *
     * @return void
     */
    public function test_purchase_mode_hides_requests_navigation_with_existing_history(): void
    {
        $this->enableCustomers();
        $customer = $this->customer('owner@example.test');
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        PortalSiteRequest::create(['organization_id' => $organization->id, 'title' => 'Old request', 'slug' => 'old-request',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => ['name' => 'Standard']]);
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], ['settings' => ['plan_mode' => 'purchase']]);
        $this->signInCustomer($customer);

        $this->get('/c')->assertOk()->assertDontSee('href="'.route('customer.requests.index').'"', false);
        $this->get(route('customer.requests.index'))->assertOk()->assertSee('Old request');
    }

    /**
     * Customer sign-in uses the operator's focused authentication layout.
     *
     * @return void
     */
    public function test_customer_login_uses_the_shared_authentication_layout(): void
    {
        $this->enableCustomers();
        $this->get('/c/login')->assertOk()
            ->assertSee('class="auth-main"', false)
            ->assertSee('action="'.route('customer.authenticate').'"', false)
            ->assertDontSee('id="portal-sidebar"', false);
    }

    /**
     * Previously issued signed verification links remain usable.
     *
     * @return void
     */
    public function test_legacy_signed_verification_link_remains_valid(): void
    {
        $this->enableCustomers();
        $customer = $this->customer('unverified@example.test');
        $customer->forceFill(['email_verified_at' => null])->saveOrFail();
        $this->signInCustomer($customer);
        $url = URL::temporarySignedRoute('customer.legacy.verification.verify', now()->addHour(), [
            'user' => $customer->id, 'hash' => sha1($customer->email),
        ]);

        $this->get($url)->assertRedirect(route('customer.organizations.index'));
        $this->assertNotNull($customer->fresh()->email_verified_at);
    }

    /**
     * Global requests expose only organizations owned by the current customer.
     *
     * @return void
     */
    public function test_requests_are_filtered_by_ownership(): void
    {
        $this->enableCustomers();
        $customer = $this->customer('owner@example.test');
        $owned = Organization::create(['name' => 'Owned', 'slug' => 'owned']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        PortalMembership::create(['organization_id' => $owned->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        PortalMembership::create(['organization_id' => $other->id, 'portal_user_id' => $customer->id, 'role' => 'reader']);
        foreach ([[$owned, 'Visible request'], [$other, 'Private request']] as [$organization, $title]) {
            PortalSiteRequest::create(['organization_id' => $organization->id, 'title' => $title, 'slug' => str_replace(' ', '-', strtolower($title)),
                'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => ['name' => 'Standard']]);
        }
        $this->signInCustomer($customer);

        $this->get('/c/requests')->assertOk()->assertSee('Visible request')->assertDontSee('Private request');
    }

    /**
     * Customers without billing or request access do not see those navigation links.
     *
     * @return void
     */
    public function test_reader_navigation_hides_owner_only_sections(): void
    {
        $this->enableCustomers();
        $customer = $this->customer('reader@example.test');
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'reader']);
        $this->signInCustomer($customer);

        $this->get('/c')->assertOk()
            ->assertDontSee('href="'.route('customer.requests.index').'"', false)
            ->assertDontSee('href="'.route('customer.invoices.index').'"', false);
    }

    /**
     * The shared header uses the identity for the current portal, not the other guard.
     *
     * @return void
     */
    public function test_header_keeps_concurrent_operator_and_customer_sessions_separate(): void
    {
        $this->enableCustomers();
        $this->signInManager();
        $customer = $this->customer('customer@example.test');
        $this->signInCustomer($customer);

        $this->get('/c')->assertOk()->assertSee('customer@example.test')->assertDontSee('manager@example.test')
            ->assertSee('action="'.route('customer.logout').'"', false);
        $this->get('/')->assertOk()->assertSee('manager@example.test')->assertDontSee('customer@example.test')
            ->assertSee('action="'.route('logout').'"', false);
    }

    /**
     * Global requests do not reveal an organization that requires MFA until enrollment.
     *
     * @return void
     */
    public function test_requests_exclude_organizations_pending_two_factor_authentication(): void
    {
        $this->enableCustomers();
        $customer = $this->customer('owner@example.test');
        $organization = Organization::create(['name' => 'Protected', 'slug' => 'protected']);
        $organization->forceFill(['require_customer_mfa' => true])->saveOrFail();
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        PortalSiteRequest::create(['organization_id' => $organization->id, 'title' => 'Protected request', 'slug' => 'protected-request',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => ['name' => 'Standard']]);
        $this->signInCustomer($customer);

        $this->get('/c')->assertOk()->assertDontSee('Protected</td>', false)
            ->assertSee('Some organizations require two-factor authentication')
            ->assertSee('href="'.route('customer.mfa.show').'"', false)
            ->assertDontSee('href="'.route('customer.invoices.index').'"', false);
        $this->get('/c/requests')->assertOk()->assertDontSee('Protected request');
        $this->get("/c/organizations/{$organization->id}")->assertRedirect(route('customer.mfa.show'));
    }

    /**
     * Enable the customer portal.
     *
     * @return void
     */
    private function enableCustomers(): void
    {
        config(['services.aeris_worker.local_portal_enabled' => true, 'aeris.organizations_enabled' => true]);
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->customer_portals_enabled = true;
        $settings->saveOrFail();
    }

    /**
     * Create a verified customer account.
     *
     * @param  string  $email  Unique email address.
     * @return PortalUser
     */
    private function customer(string $email): PortalUser
    {
        $customer = PortalUser::create(['name' => 'Customer', 'email' => $email, 'password' => 'customer-password']);
        $customer->forceFill(['email_verified_at' => now()])->saveOrFail();

        return $customer;
    }

    /**
     * Authenticate without using the operator guard.
     *
     * @param  PortalUser  $customer  Customer account.
     * @return void
     */
    private function signInCustomer(PortalUser $customer): void
    {
        $this->actingAs($customer, 'customer')->withSession([
            'customer_password_version' => hash_hmac('sha256', $customer->password, config('app.key')),
        ]);
    }
}
