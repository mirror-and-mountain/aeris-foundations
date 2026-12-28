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
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\PortalMail;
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
        FeatureConfiguration::create(['feature' => 'service:web-hosting', 'scope_key' => 'operator', 'settings' => ['application_meros' => true]]);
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
        $allowed = $org->sites()->create(['application' => 'meros', 'title' => 'Allowed', 'slug' => 'allowed']);
        $hidden = $org->sites()->create(['application' => 'meros', 'title' => 'Hidden', 'slug' => 'hidden']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $foreign = $other->sites()->create(['application' => 'meros', 'title' => 'Foreign', 'slug' => 'foreign']);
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
        $this->putJson($url, ['events' => ['billing.subscription_ending'], 'recipients' => 'admin@example.test'])->assertUnprocessable();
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
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $hidden = $org->sites()->create(['application' => 'meros', 'title' => 'Hidden', 'slug' => 'hidden']);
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
     * Let owners choose organization-wide notifications while billing endings always reach the billing contact.
     *
     * @return void
     */
    public function test_organization_notifications_are_owner_only_and_subscription_endings_are_always_sent(): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $org->forceFill(['billing_email' => 'accounts@example.test'])->save();
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $owner = $this->customer('owner@example.test');
        $admin = $this->customer('admin@example.test');
        $ownerMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        AlertDelivery::query()->delete();
        $url = "/c/organizations/{$org->id}/alerts";
        $settingsUrl = route('customer.organizations.settings', ['organization' => $org->id, 'section' => 'notifications']);
        $this->signIn($admin);
        $this->get($url)->assertForbidden();
        $this->put($url, ['events' => ['organization.user_created'], 'recipients' => 'admin@example.test'])->assertForbidden();
        $this->signIn($owner);
        $this->get($url)->assertRedirect($settingsUrl.'#notifications');
        $this->get($settingsUrl)->assertOk()->assertSee('id="notifications"', false)->assertSee('owner@example.test')
            ->assertSee('New organisation user')->assertSee('Stripe emails invoices')->assertDontSee('value="billing.', false);
        $this->putJson($url, ['events' => ['billing.subscription_ending'], 'recipients' => 'owner@example.test'])->assertUnprocessable();
        $this->put($url, ['events' => ['organization.user_created', 'environment.created'], 'recipients' => 'team@example.test'])->assertSessionHasNoErrors();
        $this->assertSame("customer-organization:{$org->id}", AlertRecipientGroup::sole()->scope);
        $this->get($settingsUrl)->assertOk()->assertSee('value="organization.user_created" checked', false);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $this->customer('new@example.test')->id, 'role' => 'reader']);
        $site->environments()->create(['name' => 'production', 'status' => 'ready']);
        $this->assertEqualsCanonicalizing(['organization.user_created', 'environment.created'],
            AlertDelivery::where('recipient', 'team@example.test')->pluck('type')->all());
        AlertDelivery::query()->delete();
        app(AlertEvents::class)->billing($org->id, AlertType::BillingSubscriptionCreated, 'sub_1:created');
        $this->assertSame(0, AlertDelivery::where('audience', 'customer')->count());
        app(AlertEvents::class)->billing($org->id, AlertType::BillingSubscriptionEnding, 'sub_1:ending', ['ends_at' => now()->addMonth()->toIso8601String()]);
        app(AlertEvents::class)->billing($org->id, AlertType::BillingSubscriptionEnding, 'sub_1:ending');
        $delivery = AlertDelivery::where('audience', 'customer')->sole();
        $this->assertSame('accounts@example.test', $delivery->recipient);
        $this->deliver($delivery);
        $this->assertSame('sent', $delivery->fresh()->state);
        $message = quoted_printable_decode(Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage()->toString());
        $this->assertStringContainsString("/c/organizations/{$org->id}/settings?section=billing#billing-contact", $message);
        $org->forceFill(['billing_email' => null])->save();
        app(AlertEvents::class)->billing($org->id, AlertType::BillingSubscriptionEnding, 'sub_2:ending');
        $pending = AlertDelivery::where('audience', 'customer')->where('state', 'pending')->sole();
        $this->assertSame('owner@example.test', $pending->recipient);
        $ownerMembership->update(['role' => 'site_admin']);
        $this->deliver($pending);
        $this->assertSame('cancelled', $pending->fresh()->state);
    }

    /**
     * Hide organisation and site notifications for sites while the Web Hosting service is off, keeping saved choices.
     *
     * @return void
     */
    public function test_site_notifications_require_the_web_hosting_service(): void
    {
        $org = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        $url = "/c/organizations/{$org->id}/alerts";
        $settingsUrl = route('customer.organizations.settings', ['organization' => $org->id, 'section' => 'notifications']);
        $this->put($url, ['events' => ['organization.user_created', 'environment.created'], 'recipients' => 'team@example.test'])->assertSessionHasNoErrors();
        FeatureConfiguration::where('feature', 'service:web-hosting')->firstOrFail()->update(['settings' => ['application_meros' => false]]);
        $this->get($settingsUrl)->assertOk()->assertSee('New organisation user')->assertDontSee('Site Environments');
        $this->get("/c/organizations/{$org->id}/sites/{$site->id}")->assertOk()->assertDontSee('id="site-alerts"', false);
        $this->putJson($url, ['events' => ['environment.created'], 'recipients' => 'team@example.test'])->assertUnprocessable();
        $this->putJson("/c/organizations/{$org->id}/sites/{$site->id}/alerts", ['events' => ['backup.failed'], 'recipients' => 'team@example.test'])
            ->assertUnprocessable();
        $this->put($url, ['events' => [], 'recipients' => 'team@example.test'])->assertSessionHasNoErrors();
        $this->assertSame(['environment.created'], AlertRecipientGroup::sole()->events);
    }

    /**
     * Enforce organization MFA policy on the organization and site notification routes.
     *
     * @return void
     */
    public function test_alert_routes_enforce_organization_mfa_policy(): void
    {
        $required = Organization::create(['name' => 'Required', 'slug' => 'required']);
        $required->forceFill(['require_customer_mfa' => true])->save();
        $optional = Organization::create(['name' => 'Optional', 'slug' => 'optional']);
        $site = $required->sites()->create(['application' => 'meros', 'title' => 'Allowed', 'slug' => 'allowed']);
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
            ->assertRedirect(route('customer.organizations.settings', ['organization' => $optional->id, 'section' => 'notifications']).'#notifications');
        $customer->forceFill(['two_factor_secret' => 'test-secret', 'two_factor_confirmed_at' => now()])->save();
        $this->signIn($customer);
        $this->withSession(['customer_mfa_proof' => $customer->mfaSessionProof()]);
        $this->get($url)->assertRedirect(route('customer.organizations.settings', ['organization' => $required->id, 'section' => 'notifications']).'#notifications');
        $this->get(route('customer.organizations.settings', ['organization' => $required->id, 'section' => 'notifications']))->assertOk()->assertSee('id="notifications"', false);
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
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Allowed', 'slug' => 'allowed']);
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
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Allowed', 'slug' => 'allowed']);
        $hidden = $org->sites()->create(['application' => 'meros', 'title' => 'Hidden', 'slug' => 'hidden']);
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
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Allowed', 'slug' => 'allowed']);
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
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Allowed', 'slug' => 'allowed']);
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
