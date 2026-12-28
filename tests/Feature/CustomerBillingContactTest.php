<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use MM\Aeris\Alerts\Models\AlertDelivery;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerBillingAlerts;
use MM\Aeris\CustomerPortal\Services\CustomerMail;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Livewire\OrganizationManager;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Users\Models\User;
use Tests\TestCase;

class CustomerBillingContactTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private PortalUser $owner;

    /**
     * Enable customer portals with Stripe and an owner whose organisation has a Stripe customer.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        PortalSetting::current()->forceFill(['customer_portals_enabled' => true])->save();
        Integration::create(['provider' => 'stripe', 'enabled' => true,
            'credentials' => ['secret_key' => 'sk_test_123', 'webhook_secret' => 'whsec_123'], 'settings' => []]);
        $this->organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->organization->forceFill(['billing_name' => 'Old Name', 'billing_email' => 'old@example.test',
            'billing_contact_updated_at' => now()->subDay(), 'billing_contact_synced_at' => now()->subDay()])->save();
        PortalBillingAccount::create(['organization_id' => $this->organization->id, 'stripe_customer_id' => 'cus_1']);
        $this->owner = PortalUser::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'customer-password']);
        $this->owner->forceFill(['email_verified_at' => now()])->save();
        PortalMembership::create(['organization_id' => $this->organization->id, 'portal_user_id' => $this->owner->id, 'role' => 'owner']);
    }

    /**
     * Authenticate with a valid customer session.
     *
     * @param  PortalUser  $user  Customer account.
     * @return void
     */
    private function signIn(PortalUser $user): void
    {
        $this->actingAs($user, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $user->password, config('app.key'))]);
    }

    /**
     * Deliver a signed Stripe webhook.
     *
     * @param  array<string, mixed>  $event  Event body.
     * @return TestResponse
     */
    private function webhook(array $event): TestResponse
    {
        $body = json_encode($event + ['livemode' => false], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $header = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_123');

        return $this->call('POST', '/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $header], $body);
    }

    /**
     * Owners save the billing contact and push it to the organisation's Stripe customer; failures stay pending.
     *
     * @return void
     */
    public function test_owner_updates_billing_contact_and_syncs_it_to_stripe(): void
    {
        $admin = PortalUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'customer-password']);
        $admin->forceFill(['email_verified_at' => now()])->save();
        PortalMembership::create(['organization_id' => $this->organization->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $url = "/c/organizations/{$this->organization->id}/billing/contact";
        $contact = ['billing_name' => 'Accounts', 'billing_email' => 'Accounts@Example.test', 'billing_address_line1' => '1 High Street',
            'billing_city' => 'London', 'billing_postal_code' => 'N1 1AA', 'billing_country' => 'gb'];
        $this->signIn($admin);
        $this->put($url, $contact)->assertForbidden();
        $this->signIn($this->owner);
        $this->put($url, ['billing_name' => '', 'billing_email' => 'invalid'])->assertSessionHasErrors(['billing_name', 'billing_email']);
        $this->put($url, ['billing_country' => 'GBR'] + $contact)->assertSessionHasErrors('billing_country');
        $stripeUp = true;
        Http::fake(function (ClientRequest $request) use (&$stripeUp) {
            return match (true) {
                ! $stripeUp => Http::response(['error' => ['message' => 'unavailable']], 503),
                str_ends_with($request->url(), '/v1/customers/cus_1') => Http::response(['id' => 'cus_1']),
                default => Http::response(['data' => [], 'has_more' => false]),
            };
        });
        $this->put($url, $contact)->assertSessionHasNoErrors()->assertSessionHas('status', 'Billing contact saved and updated in Stripe.');
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://api.stripe.com/v1/customers/cus_1'
            && $request['name'] === 'Accounts' && $request['email'] === 'accounts@example.test'
            && $request['address']['line1'] === '1 High Street' && $request['address']['country'] === 'GB'
            && $request['address']['line2'] === '');
        $organization = $this->organization->fresh();
        $this->assertSame(['Accounts', 'accounts@example.test', 'GB'], [$organization->billing_name, $organization->billing_email, $organization->billing_country]);
        $this->assertTrue($organization->billing_contact_synced_at->gte($organization->billing_contact_updated_at));

        $this->travel(5)->seconds();
        $stripeUp = false;
        $this->put($url, ['billing_name' => 'Finance'] + $contact)->assertSessionHas('status', fn ($status) => str_contains($status, 'could not be updated'));
        $this->assertSame('Finance', $this->organization->fresh()->billing_name);
        $stripeUp = true;
        $this->get("/c/organizations/{$this->organization->id}/settings?section=billing")->assertOk()
            ->assertSee('The latest billing contact change has not reached Stripe yet.')->assertSee('Finance');
        $this->get("/c/organizations/{$this->organization->id}/billing")->assertOk()->assertDontSee('id="billing-contact"', false);
    }

    /**
     * Operator billing contact changes use the same Stripe sync and pending warning as customer changes.
     *
     * @return void
     */
    public function test_operator_updates_customer_billing_contact_and_reports_sync_failures(): void
    {
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.test',
            'password' => 'operator-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $up = true;
        Http::fake(function (ClientRequest $request) use (&$up) {
            return $up ? Http::response(['id' => 'cus_1']) : Http::response(['error' => ['message' => 'unavailable']], 503);
        });
        $url = route('organizations.customer-billing-contact.update', $this->organization);
        $this->put($url, ['billing_name' => 'Finance', 'billing_email' => 'FINANCE@example.test', 'billing_country' => 'gb'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Billing contact saved and updated in Stripe.');
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://api.stripe.com/v1/customers/cus_1'
            && $request['name'] === 'Finance' && $request['email'] === 'finance@example.test' && $request['address']['country'] === 'GB');
        $this->travel(5)->seconds();
        $up = false;
        $this->put($url, ['billing_name' => 'Accounts', 'billing_email' => 'accounts@example.test'])
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'could not be updated'));
        $this->assertSame('accounts@example.test', $this->organization->fresh()->billing_email);
        $this->get(route('organizations.settings', ['organization' => $this->organization, 'section' => 'billing']))->assertOk()
            ->assertSee('The latest billing contact change has not reached Stripe yet.')->assertSee('Accounts');
        $this->signIn($this->owner);
        $this->get(route('customer.organizations.settings', ['organization' => $this->organization, 'section' => 'billing']))->assertOk()
            ->assertSee('The latest billing contact change has not reached Stripe yet.')->assertSee('Accounts');
    }

    /**
     * Stripe customer changes are copied back unless they are stale, duplicated or for a shared customer.
     *
     * @return void
     */
    public function test_customer_updated_webhook_writes_back_newer_contact_changes(): void
    {
        $customer = ['id' => 'cus_1', 'object' => 'customer', 'name' => 'Stripe Name', 'email' => 'Billing@Example.test',
            'address' => ['line1' => '2 Low Road', 'line2' => null, 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'state' => null, 'country' => 'GB']];
        $this->webhook(['id' => 'evt_old', 'type' => 'customer.updated', 'created' => now()->subDays(2)->timestamp,
            'data' => ['object' => $customer]])->assertOk();
        $this->assertSame('Old Name', $this->organization->fresh()->billing_name);
        $this->webhook(['id' => 'evt_new', 'type' => 'customer.updated', 'created' => now()->timestamp,
            'data' => ['object' => $customer]])->assertOk();
        $organization = $this->organization->fresh();
        $this->assertSame(['Stripe Name', 'billing@example.test', '2 Low Road', 'Leeds', 'GB'], [$organization->billing_name,
            $organization->billing_email, $organization->billing_address_line1, $organization->billing_city, $organization->billing_country]);
        $this->webhook(['id' => 'evt_new', 'type' => 'customer.updated', 'created' => now()->addMinute()->timestamp,
            'data' => ['object' => ['name' => 'Replayed'] + $customer]])->assertOk();
        $this->assertSame('Stripe Name', $this->organization->fresh()->billing_name);

        $other = Organization::create(['name' => 'Beta', 'slug' => 'beta']);
        PortalBillingAccount::create(['organization_id' => $other->id, 'stripe_customer_id' => 'cus_1']);
        $this->webhook(['id' => 'evt_shared', 'type' => 'customer.updated', 'created' => now()->addMinutes(2)->timestamp,
            'data' => ['object' => ['name' => 'Shared'] + $customer]])->assertOk();
        $this->assertSame('Stripe Name', $this->organization->fresh()->billing_name);
        $this->assertNull($other->fresh()->billing_name);
        $this->webhook(['id' => 'evt_bad', 'type' => 'customer.updated', 'created' => now()->timestamp,
            'data' => ['object' => ['id' => 'not-a-customer']]])->assertStatus(400);
    }

    /**
     * Verified invoice and subscription events raise billing alerts only for opted-in events, once each.
     *
     * @return void
     */
    public function test_billing_webhooks_raise_opted_in_alerts_once(): void
    {
        AlertRecipientGroup::create(['scope' => "customer-billing:{$this->organization->id}", 'organization_id' => $this->organization->id,
            'audience' => 'customer', 'recipients' => ['owner@example.test'],
            'events' => ['billing.payment_failed', 'billing.invoice_issued', 'billing.subscription_cancelled']]);
        PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $this->organization->id, 'slug' => 'shop', 'title' => 'Shop',
            'portal_plan_id' => PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']])->id,
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => []])
            ->subscription->update(['stripe_subscription_id' => 'sub_1']);
        $invoice = ['id' => 'in_1', 'object' => 'invoice', 'customer' => 'cus_1', 'subscription' => 'sub_1', 'number' => 'INV-0001',
            'status' => 'open', 'collection_method' => 'charge_automatically', 'amount_due' => 1250, 'amount_paid' => 0,
            'currency' => 'gbp', 'attempt_count' => 1];
        $this->webhook(['id' => 'evt_1', 'type' => 'invoice.payment_failed', 'created' => now()->timestamp, 'data' => ['object' => $invoice]])->assertOk();
        $this->webhook(['id' => 'evt_2', 'type' => 'invoice.payment_failed', 'created' => now()->timestamp, 'data' => ['object' => $invoice]])->assertOk();
        $this->webhook(['id' => 'evt_3', 'type' => 'invoice.finalized', 'created' => now()->timestamp,
            'data' => ['object' => ['id' => 'in_2', 'amount_due' => 0] + $invoice]])->assertOk();
        $this->webhook(['id' => 'evt_4', 'type' => 'invoice.paid', 'created' => now()->timestamp,
            'data' => ['object' => ['status' => 'paid', 'amount_paid' => 1250] + $invoice]])->assertOk();
        $delivery = AlertDelivery::sole();
        $this->assertSame('billing.payment_failed', $delivery->type);
        $this->assertSame('owner@example.test', $delivery->recipient);
        $this->assertSame(['INV-0001', 'GBP 12.50', 'Shop'], [$delivery->context['invoice'], $delivery->context['amount'], $delivery->context['site']]);
        $this->webhook(['id' => 'evt_5', 'type' => 'customer.subscription.deleted', 'created' => now()->timestamp,
            'data' => ['object' => ['id' => 'sub_1', 'object' => 'subscription', 'customer' => 'cus_1', 'status' => 'canceled']]])->assertOk();
        $this->assertSame(['billing.payment_failed', 'billing.subscription_cancelled'], AlertDelivery::orderBy('created_at')->orderBy('id')->pluck('type')->sort()->values()->all());
    }

    /**
     * Daily card checks alert once for cards expiring this month or next.
     *
     * @return void
     */
    public function test_card_expiry_check_alerts_once_for_cards_expiring_soon(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 15));
        AlertRecipientGroup::create(['scope' => "customer-billing:{$this->organization->id}", 'organization_id' => $this->organization->id,
            'audience' => 'customer', 'recipients' => ['owner@example.test'], 'events' => ['billing.card_expiring']]);
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']])->id;
        foreach (['sub_soon' => 'Soon', 'sub_later' => 'Later'] as $subscription => $title) {
            PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $this->organization->id, 'slug' => strtolower($title), 'title' => $title,
                'portal_plan_id' => $plan, 'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => []])
                ->subscription->update(['stripe_subscription_id' => $subscription]);
        }
        Http::fake(function (ClientRequest $request) {
            $soon = str_contains($request->url(), 'sub_soon');

            return Http::response(['id' => $soon ? 'sub_soon' : 'sub_later', 'default_payment_method' => ['id' => $soon ? 'pm_soon' : 'pm_later',
                'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => $soon ? 2 : 6, 'exp_year' => 2027]]]);
        });
        app(CustomerBillingAlerts::class)->checkExpiringCards();
        app(CustomerBillingAlerts::class)->checkExpiringCards();
        Http::assertSent(fn (ClientRequest $request) => str_contains(urldecode($request->url()), 'expand[0]=default_payment_method'));
        $delivery = AlertDelivery::sole();
        $this->assertSame('billing.card_expiring', $delivery->type);
        $this->assertSame('Visa •••• 4242 (02/2027)', $delivery->context['card']);
    }

    /**
     * Operators must give new organisations a billing contact while customer portals are enabled.
     *
     * @return void
     */
    public function test_operator_organization_creation_requires_billing_contact_when_customer_portals_are_enabled(): void
    {
        $operator = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        Livewire::test(OrganizationManager::class, ['creationOnly' => true])->set('name', 'Example')->set('slug', 'example')
            ->call('create')->assertHasErrors(['billingName', 'billingEmail'])
            ->set('billingName', 'Accounts')->set('billingEmail', 'Accounts@Example.test')->call('create')->assertHasNoErrors();
        $organization = Organization::where('slug', 'example')->sole();
        $this->assertSame(['Accounts', 'accounts@example.test'], [$organization->billing_name, $organization->billing_email]);
        $this->assertDatabaseMissing('portal_invitations', ['organization_id' => $organization->id]);
        PortalSetting::current()->forceFill(['customer_portals_enabled' => false])->save();
        Livewire::test(OrganizationManager::class, ['creationOnly' => true])
            ->assertDontSee('organization-billing-name')->assertDontSee('organization-billing-email')
            ->assertDontSee('Add the billing contact as an organization user')
            ->set('name', 'Other')->set('slug', 'other')
            ->call('create')->assertHasNoErrors();
        $this->assertNull(Organization::where('slug', 'other')->sole()->billing_name);
    }

    /**
     * A new billing contact receives an operator invitation with the selected role.
     *
     * @return void
     */
    public function test_operator_can_invite_billing_contact_during_organization_creation(): void
    {
        $operator = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $token = null;
        $this->mock(CustomerMail::class)->shouldReceive('raw')->once()->andReturnUsing(function (string $body) use (&$token): void {
            $this->assertSame(1, preg_match('~/c/invitations/([a-f0-9]{64})~', $body, $matches));
            $token = $matches[1];
        });
        Livewire::test(OrganizationManager::class, ['creationOnly' => true])
            ->assertSee('organization-billing-name')->assertSee('organization-billing-email')
            ->assertSee('Add the billing contact as an organization user')
            ->set('name', 'Example')->set('slug', 'example')->set('billingName', 'Accounts')
            ->set('billingEmail', 'Accounts@Example.test')->set('inviteBillingContact', true)->set('billingContactRole', 'owner')
            ->call('create')->assertHasNoErrors();
        $organization = Organization::where('slug', 'example')->sole();
        $invitation = PortalInvitation::where('organization_id', $organization->id)->sole();
        $this->assertSame(['accounts@example.test', 'owner', 'operator', $operator->id, []],
            [$invitation->email, $invitation->role, $invitation->issuer_type, $invitation->operator_invited_by, $invitation->site_ids]);
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->post("/c/invitations/$token", ['name' => 'Accounts', 'password' => 'customer-password',
            'password_confirmation' => 'customer-password'])->assertRedirect("/c/organizations/{$organization->id}");
        $this->assertDatabaseHas('portal_memberships', ['organization_id' => $organization->id, 'role' => 'owner']);
    }

    /**
     * An existing billing contact is added directly with the default reader role.
     *
     * @return void
     */
    public function test_operator_can_add_existing_billing_contact_during_organization_creation(): void
    {
        $operator = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->mock(CustomerMail::class)->shouldNotReceive('raw');
        Livewire::test(OrganizationManager::class, ['creationOnly' => true])
            ->set('name', 'Example')->set('slug', 'example')->set('billingName', 'Owner')
            ->set('billingEmail', 'OWNER@example.test')->set('inviteBillingContact', true)->call('create')->assertHasNoErrors();
        $organization = Organization::where('slug', 'example')->sole();
        $this->assertDatabaseHas('portal_memberships', ['organization_id' => $organization->id, 'portal_user_id' => $this->owner->id, 'role' => 'reader']);
        $this->assertDatabaseMissing('portal_invitations', ['organization_id' => $organization->id]);
    }

    /**
     * Delivery failure preserves the organization and allows the invitation to be resent.
     *
     * @return void
     */
    public function test_failed_billing_contact_invitation_reports_a_recoverable_warning(): void
    {
        $operator = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->mock(CustomerMail::class)->shouldReceive('raw')->once()->andThrow(new \RuntimeException('mail unavailable'));
        Livewire::test(OrganizationManager::class, ['creationOnly' => true])
            ->set('name', 'Example')->set('slug', 'example')->set('billingName', 'Accounts')
            ->set('billingEmail', 'accounts@example.test')->set('inviteBillingContact', true)->call('create')->assertHasNoErrors()
            ->assertSessionHas('status_type', 'warning')
            ->assertSessionHas('status', 'Organization created, but the invitation email could not be sent. Resend it from the organization users page.');
        $organization = Organization::where('slug', 'example')->sole();
        $this->assertDatabaseHas('portal_invitations', ['organization_id' => $organization->id, 'email' => 'accounts@example.test', 'role' => 'reader']);
    }

    /**
     * Reject invalid roles and invitations when Customer Services are disabled.
     *
     * @return void
     */
    public function test_billing_contact_invitation_checks_role_and_customer_services(): void
    {
        $operator = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $form = Livewire::test(OrganizationManager::class, ['creationOnly' => true])
            ->set('name', 'Example')->set('slug', 'example')->set('billingName', 'Accounts')->set('inviteBillingContact', true)
            ->call('create')->assertHasErrors('billingEmail')
            ->set('billingEmail', 'accounts@example.test')->set('billingContactRole', 'site_admin')
            ->call('create')->assertHasErrors('billingContactRole');
        PortalSetting::current()->forceFill(['customer_portals_enabled' => false])->save();
        $form->set('billingContactRole', 'reader')->call('create')->assertHasErrors('inviteBillingContact');
        $this->assertDatabaseMissing('organizations', ['slug' => 'example']);
    }

    /**
     * Organization creation cannot be submitted after an operator loses super administrator access.
     *
     * @return void
     */
    public function test_organization_creation_rechecks_operator_access(): void
    {
        $operator = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $form = Livewire::test(OrganizationManager::class, ['creationOnly' => true])
            ->set('name', 'Example')->set('slug', 'example')->set('billingName', 'Accounts')
            ->set('billingEmail', 'accounts@example.test')->set('inviteBillingContact', true);
        $operator->update(['role' => 'organization_manager']);
        $form->call('create')->assertForbidden();
        $this->assertDatabaseMissing('organizations', ['slug' => 'example']);
    }
}
