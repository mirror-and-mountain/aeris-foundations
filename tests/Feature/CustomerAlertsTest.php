<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertDelivery;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\Alerts\Services\AlertDeliveries;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\CustomerPortal\Controllers\CustomerAlertController;
use MM\Aeris\CustomerPortal\Middleware\CustomerAuthenticated;
use MM\Aeris\CustomerPortal\Middleware\CustomerPortalEnabled;
use MM\Aeris\CustomerPortal\Models\CustomerAlertSubscription;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\PortalMail;
use MM\Aeris\Users\Models\User;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CustomerAlertsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Configure customer access and the integration routes under test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $settings = PortalSetting::current();
        $settings->forceFill(['customer_portals_enabled' => true])->save();
        Route::middleware(['web', CustomerPortalEnabled::class, CustomerAuthenticated::class])
            ->prefix('c')->name('customer.')->group(function (): void {
                Route::get('/organizations/{organization}/alerts', [CustomerAlertController::class, 'show'])->name('alerts.show');
                Route::put('/organizations/{organization}/alerts', [CustomerAlertController::class, 'update'])->name('alerts.update');
            });
    }

    /**
     * Create a verified customer account.
     *
     * @param  string  $email  Customer email address.
     * @return PortalUser
     */
    private function customer(string $email): PortalUser
    {
        $user = PortalUser::create(['name' => 'Customer', 'email' => $email, 'password' => 'customer-password']);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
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
     * Lease and process one queued alert.
     *
     * @param  AlertDelivery  $delivery  Pending outbox record.
     * @return void
     */
    private function deliver(AlertDelivery $delivery): void
    {
        $lease = (string) Str::uuid();
        $delivery->update(['lease' => $lease, 'leased_until' => now()->addMinutes(5)]);
        app(AlertDeliveries::class)->send($delivery->id, $lease);
    }

    /**
     * Keep site administrator alerts personal and limited to assigned sites.
     *
     * @return void
     */
    public function test_site_alerts_are_personal_and_only_accept_authorized_sites(): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $allowed = $org->sites()->create(['title' => 'Allowed', 'slug' => 'allowed']);
        $hidden = $org->sites()->create(['title' => 'Hidden', 'slug' => 'hidden']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $foreign = $other->sites()->create(['title' => 'Foreign', 'slug' => 'foreign']);
        $admin = $this->customer('admin@example.test');
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $membership->sites()->attach($allowed);
        $this->signIn($admin);
        $url = "/c/organizations/{$org->id}/sites/{$allowed->id}/alerts";
        $this->get("/c/organizations/{$org->id}/sites/{$allowed->id}")->assertOk()->assertSee('id="site-alerts"', false)
            ->assertSee('admin@example.test');
        $this->get("/c/organizations/{$org->id}/alerts")->assertForbidden();
        $valid = ['events' => ['backup.failed'], 'recipients' => 'admin@example.test'];
        $this->put("/c/organizations/{$org->id}/sites/{$hidden->id}/alerts", $valid)->assertNotFound();
        $this->put("/c/organizations/{$org->id}/sites/{$foreign->id}/alerts", $valid)->assertNotFound();
        $this->put("/c/organizations/{$other->id}/sites/{$foreign->id}/alerts", $valid)->assertNotFound();
        $this->putJson($url, ['events' => ['user.created'], 'recipients' => 'admin@example.test'])->assertUnprocessable();
        $this->putJson($url, ['events' => ['billing.payment_failed'], 'recipients' => 'admin@example.test'])->assertUnprocessable();
        $this->putJson($url, ['events' => ['backup.failed']])->assertUnprocessable();
        $this->put($url, ['events' => ['backup.failed'], 'recipients' => "shared@example.test\nadmin@example.test"])
            ->assertRedirect("/c/organizations/{$org->id}/sites/{$allowed->id}#site-alerts");
        $group = AlertRecipientGroup::sole();
        $this->assertSame("customer-site-member:{$membership->id}:{$allowed->id}", $group->scope);
        $this->assertSame($membership->id, $group->portal_membership_id);
        $this->assertSame(['backup.failed'], $group->events);
        $this->assertSame(['shared@example.test', 'admin@example.test'], $group->recipients);
        $this->assertSame([$allowed->id], $group->sites()->pluck('sites.id')->all());
        $this->put($url, [])->assertSessionHasNoErrors();
        $this->assertSame([], $group->fresh()->events);
        $membership->update(['role' => 'reader']);
        $this->get("/c/organizations/{$org->id}/sites/{$allowed->id}")->assertOk()->assertDontSee('id="site-alerts"', false);
        $this->put($url, [])->assertForbidden();
    }

    /**
     * Share owner site alerts, isolate site administrators, and recheck recipients before sending.
     *
     * @return void
     */
    public function test_shared_owner_and_site_administrator_recipients_are_scoped_and_rechecked(): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $site = $org->sites()->create(['title' => 'Site', 'slug' => 'site']);
        $hidden = $org->sites()->create(['title' => 'Hidden', 'slug' => 'hidden']);
        $owner = $this->customer('owner@example.test');
        $secondOwner = $this->customer('owner2@example.test');
        $admin = $this->customer('admin@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $secondOwner->id, 'role' => 'owner']);
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $membership->sites()->attach($site);
        $page = "/c/organizations/{$org->id}/sites/{$site->id}";
        $this->signIn($owner);
        $this->put($page.'/alerts', ['events' => ['environment.created'], 'recipients' => "shared@example.test\nowner@example.test"])->assertSessionHasNoErrors();
        $this->signIn($secondOwner);
        $this->get($page)->assertOk()->assertSee('shared@example.test');
        $this->signIn($admin);
        $this->get($page)->assertOk()->assertDontSee('shared@example.test');
        $this->put($page.'/alerts', ['events' => ['environment.created'], 'recipients' => 'admin-alerts@example.test'])->assertSessionHasNoErrors();
        $site->environments()->create(['name' => 'production', 'status' => 'ready']);
        $hidden->environments()->create(['name' => 'production', 'status' => 'ready']);
        $this->assertEqualsCanonicalizing(['shared@example.test', 'owner@example.test', 'admin-alerts@example.test'], AlertDelivery::pluck('recipient')->all());
        $pending = AlertDelivery::where('recipient', 'admin-alerts@example.test')->sole();
        $membership->sites()->detach($site);
        $this->deliver($pending);
        $this->assertSame('cancelled', $pending->fresh()->state);
        $pending = AlertDelivery::where('recipient', 'shared@example.test')->sole();
        $this->deliver($pending);
        $this->assertSame('sent', $pending->fresh()->state);
        $pending = AlertDelivery::where('recipient', 'owner@example.test')->sole();
        $org->forceFill(['require_customer_mfa' => true])->save();
        $this->deliver($pending);
        $this->assertSame('cancelled', $pending->fresh()->state);
        $owner->forceFill(['two_factor_secret' => 'test-secret', 'two_factor_confirmed_at' => now()])->save();
        $site->environments()->create(['name' => 'staging', 'status' => 'ready']);
        $this->assertSame(2, AlertDelivery::where('state', 'pending')->count());
    }

    /**
     * Restrict billing alerts to owners and deliver them only to the organization billing group.
     *
     * @return void
     */
    public function test_billing_alerts_are_owner_only_and_link_to_billing(): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $org->forceFill(['billing_email' => 'accounts@example.test'])->save();
        $owner = $this->customer('owner@example.test');
        $admin = $this->customer('admin@example.test');
        $ownerMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $url = "/c/organizations/{$org->id}/alerts";
        $settingsUrl = route('customer.organizations.settings', ['organization' => $org->id, 'section' => 'billing']);
        $this->signIn($admin);
        $this->get($url)->assertForbidden();
        $this->put($url, ['events' => ['billing.payment_failed'], 'recipients' => 'admin@example.test'])->assertForbidden();
        $this->signIn($owner);
        $this->get($url)->assertRedirect($settingsUrl.'#billing-alerts');
        $this->get($settingsUrl)->assertOk()->assertSee('id="billing-alerts"', false)
            ->assertSee('accounts@example.test')->assertSee('Payment failed')->assertDontSee('Environment created');
        $this->putJson($url, ['events' => ['environment.created'], 'recipients' => 'owner@example.test'])->assertUnprocessable();
        $this->put($url, ['events' => ['billing.payment_failed'], 'recipients' => 'accounts@example.test'])->assertSessionHasNoErrors();
        $this->assertSame("customer-billing:{$org->id}", AlertRecipientGroup::sole()->scope);
        $this->get($settingsUrl)->assertOk()->assertSee('accounts@example.test')
            ->assertSee('value="billing.payment_failed" checked', false);
        app(AlertEvents::class)->billing($org->id, AlertType::BillingInvoiceIssued, 'in_1', ['site' => 'Site']);
        $this->assertSame(0, AlertDelivery::count());
        app(AlertEvents::class)->billing($org->id, AlertType::BillingPaymentFailed, 'in_1:1', ['site' => 'Site', 'invoice' => 'INV-1', 'amount' => 'GBP 12.00']);
        app(AlertEvents::class)->billing($org->id, AlertType::BillingPaymentFailed, 'in_1:1', ['site' => 'Site']);
        $delivery = AlertDelivery::sole();
        $this->assertSame('accounts@example.test', $delivery->recipient);
        $this->deliver($delivery);
        $this->assertSame('sent', $delivery->fresh()->state);
        $message = quoted_printable_decode(Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage()->toString());
        $this->assertStringContainsString("/c/organizations/{$org->id}/billing", $message);
        $this->assertStringContainsString("/c/organizations/{$org->id}/settings?section=billing#billing-alerts", $message);
        $this->assertStringContainsString('INV-1', $message);
        app(AlertEvents::class)->billing($org->id, AlertType::BillingPaymentFailed, 'in_1:2', ['site' => 'Site']);
        $pending = AlertDelivery::where('state', 'pending')->sole();
        $ownerMembership->update(['role' => 'site_admin']);
        $this->deliver($pending);
        $this->assertSame('cancelled', $pending->fresh()->state);
    }

    /**
     * Split legacy organization-wide customer alert groups into one group per site.
     *
     * @return void
     */
    public function test_migration_moves_organization_site_alerts_to_site_groups(): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $first = $org->sites()->create(['title' => 'First', 'slug' => 'first']);
        $second = $org->sites()->create(['title' => 'Second', 'slug' => 'second']);
        $customer = $this->customer('admin@example.test');
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'site_admin']);
        $shared = AlertRecipientGroup::create(['scope' => "customer:{$org->id}", 'organization_id' => $org->id, 'audience' => 'customer',
            'events' => ['backup.failed'], 'recipients' => ['team@example.test']]);
        $shared->sites()->attach([$first->id, $second->id]);
        $personal = AlertRecipientGroup::create(['scope' => "customer-member:{$membership->id}", 'organization_id' => $org->id,
            'portal_membership_id' => $membership->id, 'audience' => 'customer', 'events' => ['environment.created'], 'recipients' => ['admin@example.test']]);
        $personal->sites()->attach($first->id);
        $migration = require __DIR__.'/../../database/migrations/2026_12_19_100000_add_billing_contacts_and_site_alerts.php';
        $migration->down();
        $migration->up();
        $this->assertEqualsCanonicalizing(["customer-site:{$first->id}", "customer-site:{$second->id}", "customer-site-member:{$membership->id}:{$first->id}"],
            AlertRecipientGroup::pluck('scope')->all());
        $group = AlertRecipientGroup::where('scope', "customer-site:{$second->id}")->sole();
        $this->assertSame(['backup.failed'], $group->events);
        $this->assertSame(['team@example.test'], $group->recipients);
        $this->assertSame([$second->id], $group->sites()->pluck('sites.id')->all());
        $this->assertSame($membership->id, AlertRecipientGroup::where('scope', "customer-site-member:{$membership->id}:{$first->id}")->sole()->portal_membership_id);
    }

    /**
     * Enforce organization MFA policy on the billing alert and site alert routes.
     *
     * @return void
     */
    public function test_alert_routes_enforce_organization_mfa_policy(): void
    {
        $required = Organization::create(['name' => 'Required', 'slug' => 'required']);
        $required->forceFill(['require_customer_mfa' => true])->save();
        $optional = Organization::create(['name' => 'Optional', 'slug' => 'optional']);
        $site = $required->sites()->create(['title' => 'Allowed', 'slug' => 'allowed']);
        $customer = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $required->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        PortalMembership::create(['organization_id' => $optional->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->signIn($customer);
        $url = "/c/organizations/{$required->id}/alerts";
        $siteUrl = "/c/organizations/{$required->id}/sites/{$site->id}/alerts";
        $this->get($url)->assertRedirect(route('customer.mfa.show'));
        $this->put($siteUrl, ['events' => ['backup.failed'], 'recipients' => 'owner@example.test'])->assertRedirect(route('customer.mfa.show'));
        $this->assertDatabaseCount('alert_recipient_groups', 0);
        $this->get("/c/organizations/{$optional->id}/alerts")
            ->assertRedirect(route('customer.organizations.settings', ['organization' => $optional->id, 'section' => 'billing']).'#billing-alerts');
        $customer->forceFill(['two_factor_secret' => 'test-secret', 'two_factor_confirmed_at' => now()])->save();
        $this->signIn($customer);
        $this->withSession(['customer_mfa_proof' => $customer->mfaSessionProof()]);
        $this->get($url)->assertRedirect(route('customer.organizations.settings', ['organization' => $required->id, 'section' => 'billing']).'#billing-alerts');
        $this->get(route('customer.organizations.settings', ['organization' => $required->id, 'section' => 'billing']))->assertOk()->assertSee('id="billing-alerts"', false);
        $this->put($siteUrl, ['events' => ['backup.failed'], 'recipients' => 'owner@example.test'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('alert_recipient_groups', 1);
        $this->withSession(['customer_mfa_proof' => 'stale'])->get($url)->assertRedirect(route('customer.mfa.challenge'));
    }

    /**
     * Recheck MFA enrollment before queueing and sending protected organization alerts.
     *
     * @return void
     */
    public function test_required_mfa_enrollment_is_rechecked_for_background_alerts(): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $site = $org->sites()->create(['title' => 'Allowed', 'slug' => 'allowed']);
        $customer = $this->customer('owner@example.test');
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $subscription = CustomerAlertSubscription::create(['portal_membership_id' => $membership->id, 'events' => ['environment.created']]);
        $subscription->sites()->attach($site);
        $site->environments()->create(['name' => 'production', 'status' => 'ready']);
        $pending = AlertDelivery::sole();
        $org->forceFill(['require_customer_mfa' => true])->save();
        $this->deliver($pending);
        $this->assertSame('cancelled', $pending->fresh()->state);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        $site->environments()->create(['name' => 'staging', 'status' => 'ready']);
        $this->assertSame(1, AlertDelivery::count());
        $customer->forceFill(['two_factor_secret' => 'test-secret', 'two_factor_confirmed_at' => now()])->save();
        $environment = $site->environments()->create(['name' => 'development', 'status' => 'ready']);
        $delivery = AlertDelivery::where('state', 'pending')->sole();
        $this->deliver($delivery);
        $this->assertSame('sent', $delivery->fresh()->state);
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        app(AlertEvents::class)->environment($environment, AlertType::EnvironmentCreated, 'another-event');
        $pending = AlertDelivery::where('state', 'pending')->sole();
        $customer->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $this->deliver($pending);
        $this->assertSame('cancelled', $pending->fresh()->state);
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
    }

    /**
     * Deliver only selected authorized site events using customer-facing links.
     *
     * @return void
     */
    public function test_fanout_is_site_scoped_deduplicated_and_uses_customer_mailer_and_links(): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $site = $org->sites()->create(['title' => 'Allowed', 'slug' => 'allowed']);
        $hidden = $org->sites()->create(['title' => 'Hidden', 'slug' => 'hidden']);
        $owner = $this->customer('owner@example.test');
        $admin = $this->customer('admin@example.test');
        $ownerMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $adminMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $adminMembership->sites()->attach($site);
        foreach ([$ownerMembership, $adminMembership] as $membership) {
            $sub = CustomerAlertSubscription::create(['portal_membership_id' => $membership->id, 'events' => ['environment.created']]);
            $sub->sites()->attach([$site->id, $hidden->id]);
        }
        $environment = $site->environments()->create(['name' => 'production', 'status' => 'ready']);
        $hidden->environments()->create(['name' => 'staging', 'status' => 'ready']);
        app(AlertEvents::class)->environment($environment, AlertType::EnvironmentCreated, 'created');
        $this->assertSame(2, AlertDelivery::where('portal_user_id', $owner->id)->count());
        $this->assertSame(1, AlertDelivery::where('portal_user_id', $admin->id)->count());
        $delivery = AlertDelivery::where('portal_user_id', $admin->id)->sole();
        $mailer = Mail::mailer();
        $mail = \Mockery::mock(PortalMail::class)->makePartial();
        $mail->shouldReceive('mailer')->once()->with('customer')->passthru();
        $this->app->instance(PortalMail::class, $mail);
        $this->deliver($delivery);
        $this->assertSame('sent', $delivery->fresh()->state);
        $message = $mailer->getSymfonyTransport()->messages()->first()->getOriginalMessage()->toString();
        $message = quoted_printable_decode($message);
        $this->assertStringContainsString("/c/organizations/{$org->id}/sites/{$site->id}#site-alerts", $message);
        $this->assertStringNotContainsString('/organizations/'.$org->id.'/alerts', $message);
    }

    /**
     * Confirm customer Cloudflare acceptance and retry without fallback.
     *
     * @param  bool  $accepted  Whether the recipient was accepted.
     * @return void
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_cloudflare_customer_sender_never_falls_back_on_failure(bool $accepted): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $site = $org->sites()->create(['title' => 'Allowed', 'slug' => 'allowed']);
        $customer = $this->customer('owner@example.test');
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $subscription = CustomerAlertSubscription::create(['portal_membership_id' => $membership->id, 'events' => ['environment.created']]);
        $subscription->sites()->attach($site);
        PortalSetting::current()->forceFill(['customer_mailer' => 'cloudflare', 'customer_mail_from' => 'customers@example.test'])->save();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'credentials' => ['token' => 'synthetic-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32)]]);
        Http::fake(fn () => Http::response(['success' => true, 'result' => [
            'message_id' => '<example@example.test>', 'delivered' => [], 'queued' => $accepted ? [$customer->email] : [],
            'permanent_bounces' => [], 'suppressed_recipients' => [],
        ]]));
        $site->environments()->create(['name' => 'production', 'status' => 'ready']);
        $delivery = AlertDelivery::sole();
        $this->deliver($delivery);
        $this->assertSame($accepted ? 'sent' : 'pending', $delivery->fresh()->state);
        Http::assertSent(fn ($request) => $request['from'] === 'customers@example.test'
            && $request['recipients'] === [$customer->email]);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    /**
     * Preserve operator deliveries when rolling back customer alert storage.
     *
     * @return void
     */
    public function test_rollback_removes_customer_deliveries_without_removing_operator_deliveries(): void
    {
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.test',
            'password' => 'operator-password', 'role' => 'super_admin']);
        $customer = $this->customer('owner@example.test');
        $base = ['event_key' => hash('sha256', 'event'), 'type' => 'environment.created',
            'recipient' => 'recipient@example.test', 'context' => [], 'next_attempt_at' => now()];
        AlertDelivery::create($base + ['user_id' => $operator->id]);
        AlertDelivery::create($base + ['portal_user_id' => $customer->id]);
        $migration = require __DIR__.'/../../database/migrations/2026_12_14_120000_add_customer_alert_subscriptions.php';
        $migration->down();
        $this->assertDatabaseCount('alert_deliveries', 1);
        $this->assertDatabaseHas('alert_deliveries', ['user_id' => $operator->id]);
        $migration->up();
    }

    /**
     * Cancel pending messages after any relevant access or preference change.
     *
     * @param  string  $change  Access or preference to revoke.
     * @return void
     */
    #[TestWith(['role'])]
    #[TestWith(['assignment'])]
    #[TestWith(['optout'])]
    #[TestWith(['site-optout'])]
    #[TestWith(['email'])]
    #[TestWith(['verification'])]
    #[TestWith(['membership'])]
    #[TestWith(['feature'])]
    #[TestWith(['moved'])]
    public function test_pending_delivery_is_cancelled_when_customer_access_changes(string $change): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $site = $org->sites()->create(['title' => 'Allowed', 'slug' => 'allowed']);
        $customer = $this->customer('admin@example.test');
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'site_admin']);
        $membership->sites()->attach($site);
        $subscription = CustomerAlertSubscription::create(['portal_membership_id' => $membership->id, 'events' => ['environment.created']]);
        $subscription->sites()->attach($site);
        $site->environments()->create(['name' => 'production', 'status' => 'ready']);
        $delivery = AlertDelivery::sole();
        match ($change) {
            'role' => $membership->update(['role' => 'reader']),
            'assignment' => $membership->sites()->detach($site),
            'optout' => $subscription->update(['events' => []]),
            'site-optout' => $subscription->sites()->detach($site),
            'email' => $customer->update(['email' => 'changed@example.test']),
            'verification' => $customer->forceFill(['email_verified_at' => null])->save(),
            'membership' => $membership->delete(),
            'feature' => PortalSetting::current()->forceFill(['customer_portals_enabled' => false])->save(),
            'moved' => $site->forceFill(['organization_id' => Organization::create(['name' => 'Other', 'slug' => 'other'])->id])->save(),
        };
        $this->deliver($delivery);
        $this->assertSame('cancelled', $delivery->fresh()->state);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }
}
