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
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEmail;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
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
     * Restrict preferences and visible sites to the current authorized customer.
     *
     * @return void
     */
    public function test_preferences_are_personal_and_only_expose_and_accept_authorized_sites(): void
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
        $url = "/c/organizations/{$org->id}/alerts";
        $this->get($url)->assertOk()->assertSee('Allowed')->assertDontSee('Hidden')->assertDontSee('Foreign');
        $this->get("/c/organizations/{$other->id}/alerts")->assertNotFound();
        foreach ([$hidden->id, $foreign->id] as $id) {
            $this->putJson($url, ['events' => ['backup.failed'], 'site_ids' => [$id], 'recipients' => 'admin@example.test'])->assertUnprocessable();
        }
        $this->putJson($url, ['events' => ['user.created'], 'site_ids' => [$allowed->id]])->assertUnprocessable();
        $this->putJson($url, ['events' => ['backup.failed'], 'site_ids' => [$allowed->id], 'portal_user_id' => 999])->assertUnprocessable();
        $this->putJson($url, ['events' => ['backup.failed'], 'site_ids' => [$allowed->id]])->assertUnprocessable();
        $this->put($url, ['events' => ['backup.failed'], 'site_ids' => [$allowed->id], 'recipients' => "shared@example.test\nadmin@example.test"])->assertSessionHasNoErrors();
        $subscription = AlertRecipientGroup::sole();
        $this->assertSame(['backup.failed'], $subscription->events);
        $this->assertSame(['shared@example.test', 'admin@example.test'], $subscription->recipients);
        $this->assertSame([$allowed->id], $subscription->sites()->pluck('sites.id')->all());
        $this->put($url, [])->assertSessionHasNoErrors();
        $this->assertSame([], $subscription->fresh()->events);
        $this->assertCount(0, $subscription->sites);
        $membership->update(['role' => 'reader']);
        $this->get($url)->assertForbidden();
        $this->put($url, [])->assertForbidden();
    }

    /**
     * Share owner settings, isolate site administrators, and recheck recipients before sending.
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
        $url = "/c/organizations/{$org->id}/alerts";
        $this->signIn($owner);
        $this->put($url, ['events' => ['environment.created'], 'site_ids' => [$site->id], 'recipients' => "shared@example.test\nowner@example.test"])->assertSessionHasNoErrors();
        $this->signIn($secondOwner);
        $this->get($url)->assertOk()->assertSee('shared@example.test')->assertSee('owner@example.test');
        $this->signIn($admin);
        $this->get($url)->assertOk()->assertDontSee('shared@example.test');
        $this->put($url, ['events' => ['environment.created'], 'site_ids' => [$site->id], 'recipients' => 'admin-alerts@example.test'])->assertSessionHasNoErrors();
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
     * Enforce organization MFA policy on both alert routes without affecting other organizations.
     *
     * @return void
     */
    public function test_alert_routes_enforce_organization_mfa_policy(): void
    {
        $required = Organization::create(['name' => 'Required', 'slug' => 'required']);
        $required->forceFill(['require_customer_mfa' => true])->save();
        $optional = Organization::create(['name' => 'Optional', 'slug' => 'optional']);
        $site = $required->sites()->create(['title' => 'Allowed', 'slug' => 'allowed']);
        $customer = $this->customer('admin@example.test');
        $membership = PortalMembership::create(['organization_id' => $required->id, 'portal_user_id' => $customer->id, 'role' => 'site_admin']);
        $membership->sites()->attach($site);
        PortalMembership::create(['organization_id' => $optional->id, 'portal_user_id' => $customer->id, 'role' => 'site_admin']);
        $this->signIn($customer);
        $url = "/c/organizations/{$required->id}/alerts";
        $this->get($url)->assertRedirect(route('customer.mfa.show'));
        $this->put($url, ['events' => ['backup.failed'], 'site_ids' => [$site->id]])->assertRedirect(route('customer.mfa.show'));
        $this->assertDatabaseCount('customer_alert_subscriptions', 0);
        $this->get("/c/organizations/{$optional->id}/alerts")->assertOk();
        $customer->forceFill(['two_factor_secret' => 'test-secret', 'two_factor_confirmed_at' => now()])->save();
        $this->signIn($customer);
        $this->withSession(['customer_mfa_proof' => $customer->mfaSessionProof()]);
        $this->get($url)->assertOk()->assertSee('aria-current="page"', false);
        $this->put($url, ['events' => ['backup.failed'], 'site_ids' => [$site->id], 'recipients' => 'admin@example.test'])->assertSessionHasNoErrors();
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
        $cloudflare = \Mockery::mock(CloudflareEmail::class);
        $cloudflare->shouldReceive('customerMailer')->once()->andReturn($mailer);
        $cloudflare->shouldNotReceive('mailer');
        $this->app->instance(CloudflareEmail::class, $cloudflare);
        $this->deliver($delivery);
        $this->assertSame('sent', $delivery->fresh()->state);
        $message = $mailer->getSymfonyTransport()->messages()->first()->getOriginalMessage()->toString();
        $this->assertStringContainsString("/c/organizations/{$org->id}/alerts", $message);
        $this->assertStringNotContainsString('/organizations/'.$org->id.'/alerts', str_replace("/c/organizations/{$org->id}/alerts", '', $message));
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
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'credentials' => ['token' => 'synthetic-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32), 'email_enabled' => false,
                'customer_email_enabled' => true, 'customer_email_from' => 'customers@example.test']]);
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
