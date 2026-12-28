<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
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
                ->assertSee('href="'.route('customer.invoices.index').'"', false)
                ->assertSee('href="'.route('customer.account.show').'"', false)
                ->assertSee('id="icon-account"', false)
                ->assertSee('href="'.route('customer.organizations.show', $organization->id).'" aria-label="Manage Example">Manage</a>', false);
        }
    }

    /**
     * Organization pages expose their parent hierarchy and identify the current page.
     *
     * @return void
     */
    public function test_organization_breadcrumbs_link_to_parents_and_mark_the_current_page(): void
    {
        $this->enableCustomers();
        $customer = $this->customer('owner@example.test');
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->signInCustomer($customer);

        foreach ([
            [route('customer.organizations.show', $organization->id), ['Organizations'], 'Example'],
            [route('customer.billing.show', $organization->id), ['Organizations', 'Example'], 'Billing'],
            [route('customer.organizations.users', $organization->id), ['Organizations', 'Example'], 'Users'],
        ] as [$url, $parents, $current]) {
            $response = $this->get($url)->assertOk()->assertSee('class="breadcrumb"', false);
            $document = new \DOMDocument;
            $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document);
            $breadcrumb = $xpath->query('//nav[@class="breadcrumb"]')->item(0);

            $this->assertNotNull($breadcrumb);
            $this->assertSame('Breadcrumb', $breadcrumb->getAttribute('aria-label'));
            $this->assertSame($parents, array_map(
                static fn (\DOMElement $link): string => $link->textContent,
                iterator_to_array($xpath->query('./a', $breadcrumb))
            ));
            $currentPage = $xpath->query('./span[@aria-current="page"]', $breadcrumb)->item(0);
            $this->assertNotNull($currentPage);
            $this->assertSame($current, trim($currentPage->textContent));
        }
    }

    /**
     * Manual site requests were replaced by orders, so their pages no longer exist.
     *
     * @return void
     */
    public function test_removed_request_pages_are_not_linked_or_routed(): void
    {
        $this->enableCustomers();
        $customer = $this->customer('owner@example.test');
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $organization->id, 'title' => 'Old request', 'slug' => 'old-request',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => ['name' => 'Standard']]);
        $this->signInCustomer($customer);

        $this->get('/c')->assertOk()->assertDontSee('Site requests');
        $this->get('/c/requests')->assertNotFound();
        $this->get("/c/organizations/{$organization->id}/requests")->assertNotFound();
        $this->get(route('customer.billing.show', $organization->id))->assertOk()->assertDontSee('Old request');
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
            ->assertSee('<h1>Sign In</h1>', false)
            ->assertSee('action="'.route('customer.authenticate').'"', false)
            ->assertDontSee('id="portal-sidebar"', false);
    }

    /**
     * Keep errors and status messages below the form in both authentication realms.
     *
     * @return void
     */
    public function test_authentication_notices_follow_the_form(): void
    {
        $this->enableCustomers();
        $errors = (new ViewErrorBag)->put('default',
            new MessageBag(['email' => ['Please check your sign-in details.']]));
        foreach (['/c/login', '/login'] as $path) {
            $this->withSession(['errors' => $errors, 'status' => 'Your password has been reset.'])
                ->get($path)->assertOk()
                ->assertSeeInOrder(['<h1>Sign In</h1>', '</form>', 'data-page-notices',
                    'Please check your sign-in details.', 'Your password has been reset.'], false);
        }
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
     * Customer navigation does not reveal an organization that requires MFA until enrollment.
     *
     * @return void
     */
    public function test_navigation_excludes_organizations_pending_two_factor_authentication(): void
    {
        $this->enableCustomers();
        $customer = $this->customer('owner@example.test');
        $organization = Organization::create(['name' => 'Protected', 'slug' => 'protected']);
        $organization->forceFill(['require_customer_mfa' => true])->saveOrFail();
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $organization->id, 'title' => 'Protected request', 'slug' => 'protected-request',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => ['name' => 'Standard']]);
        $this->signInCustomer($customer);

        $this->get('/c')->assertOk()->assertDontSee('Protected</td>', false)
            ->assertSee('Some organizations require two-factor authentication')
            ->assertSee('href="'.route('customer.mfa.show').'"', false)
            ->assertDontSee('href="'.route('customer.invoices.index').'"', false);
        $this->get("/c/organizations/{$organization->id}")->assertRedirect(route('customer.mfa.show'));
    }

    /**
     * Enable the customer portal.
     *
     * @return void
     */
    private function enableCustomers(): void
    {
        config(['services.aeris_worker.local_portal_enabled' => true]);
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
