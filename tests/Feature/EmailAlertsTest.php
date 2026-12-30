<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Jobs\SendAlert;
use MM\Aeris\Alerts\Mail\AlertMessage;
use MM\Aeris\Alerts\Models\AlertDelivery;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\Alerts\Models\AlertSubscription;
use MM\Aeris\Alerts\Services\AlertDeliveries;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Alerts\Services\AlertSubscriptions;
use MM\Aeris\Backups\Jobs\RunSiteBackup;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Sites\Jobs\RunSiteRecovery;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class EmailAlertsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Configure isolated accounts, mail capture and the durable outbox dispatcher.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config(['services.aeris_worker.local_portal_enabled' => true,
            'aeris.alert_queue_connection' => 'database', 'queue.connections.database.retry_after' => 120]);
    }

    /**
     * Persist an explicit subscriber selection.
     *
     * @param  User  $user  Recipient.
     * @param  array<string>  $events  Selected events.
     * @param  Organization|null  $organization  Optional scope.
     * @return void
     */
    private function subscribe(User $user, array $events, ?Organization $organization = null): void
    {
        AlertSubscription::updateOrCreate(['user_id' => $user->id, 'scope' => AlertSubscriptions::scope($organization?->id)],
            ['organization_id' => $organization?->id, 'events' => $events]);
    }

    /**
     * Reserve one delivery for a deterministic mail attempt.
     *
     * @param  AlertDelivery  $delivery  Outbox message.
     * @return string
     */
    private function lease(AlertDelivery $delivery): string
    {
        $lease = (string) Str::uuid();
        $delivery->update(['lease' => $lease, 'leased_until' => now()->addMinutes(5), 'started_at' => null]);

        return $lease;
    }

    /**
     * Verify operator role restrictions and organisation boundaries.
     *
     * @return void
     */
    public function test_operator_recipient_settings_respect_organization_access(): void
    {
        $organization = Organization::create(['name' => 'Assigned', 'slug' => 'assigned']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $manager = User::create(['name' => 'Operator', 'email' => 'operator@example.test',
            'password' => 'operator-password', 'role' => 'organization_manager']);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->actingAs($manager);
        $this->get('/security')->assertOk()->assertDontSee('Email notifications');
        $this->get("/organizations/{$organization->id}")->assertOk()->assertDontSee('>Mail</a>', false);
        $this->get("/organizations/{$organization->id}/alerts")->assertNotFound();
        $this->get("/organizations/{$other->id}")->assertNotFound();
        $this->putJson('/settings/alerts', ['events' => ['user.created']])->assertForbidden();
        $this->putJson('/settings/alerts', ['events' => ['environment.created'], 'recipients' => 'ops@example.test'])->assertForbidden();
        $this->assertSame(0, AlertRecipientGroup::count());
    }

    /**
     * Prevent view-only accounts from changing shared recipients or infrastructure.
     *
     * @return void
     */
    public function test_view_only_users_cannot_change_shared_alert_recipients(): void
    {
        $organization = Organization::create(['name' => 'Visible', 'slug' => 'visible']);
        $user = User::create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'password' => 'viewer-password', 'role' => 'view_only']);
        $this->actingAs($user);
        $this->get("/organizations/{$organization->id}")->assertOk()->assertDontSee('>Mail</a>', false);
        $this->put('/settings/alerts', ['events' => ['environment.down'], 'recipients' => 'viewer@example.test'])->assertForbidden();
        $this->put("/organizations/{$organization->id}/details", ['name' => 'Changed', 'slug' => 'changed'])->assertForbidden();
    }

    /**
     * Deliver explicit portal-wide operator addresses once and recheck them before sending.
     *
     * @return void
     */
    public function test_explicit_operator_recipients_are_deduplicated_and_rechecked(): void
    {
        $organization = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $this->get('/settings/alerts')->assertRedirect(route('settings.mail').'#email-alerts');
        $this->get('/settings/mail')->assertOk()->assertSee('id="email-alerts"', false)->assertSee('Email recipients');
        $this->putJson('/settings/alerts', ['events' => ['environment.created']])->assertUnprocessable();
        $this->put('/settings/alerts', ['events' => ['environment.created'], 'recipients' => "ops@example.test\nshared@example.test"])->assertSessionHasNoErrors();
        $site->environments()->create(['name' => 'production', 'status' => 'ready']);
        $this->assertEqualsCanonicalizing(['ops@example.test', 'shared@example.test'], AlertDelivery::pluck('recipient')->all());
        $sent = AlertDelivery::where('recipient', 'ops@example.test')->sole();
        app(AlertDeliveries::class)->send($sent->id, $this->lease($sent));
        $this->assertSame('sent', $sent->fresh()->state);
        $pending = AlertDelivery::where('recipient', 'shared@example.test')->sole();
        $this->put('/settings/alerts', [])->assertSessionHasNoErrors();
        app(AlertDeliveries::class)->send($pending->id, $this->lease($pending));
        $this->assertSame('cancelled', $pending->fresh()->state);
    }

    /**
     * Send required operator notifications to the portal recipients, falling back to every super administrator.
     *
     * @return void
     */
    public function test_required_operator_notifications_use_portal_recipients_or_super_admins(): void
    {
        $organization = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'production', 'status' => 'ready']);
        User::create(['name' => 'Second admin', 'email' => 'second@example.test', 'password' => 'second-password-123', 'role' => 'super_admin']);
        User::create(['name' => 'Manager', 'email' => 'org-manager@example.test', 'password' => 'manager-password-123', 'role' => 'organization_manager']);
        AlertDelivery::query()->delete();
        PortalSetting::current()->forceFill(['customer_portals_enabled' => true])->save();
        $this->get('/settings/mail')->assertOk()->assertSee('Always sent')->assertSee('Provisioning failed')
            ->assertDontSee('value="provisioning.failed"', false)->assertSee('value="customer.registered"', false);
        $this->putJson('/settings/alerts', ['events' => ['backup.failed'], 'recipients' => 'ops@example.test'])->assertUnprocessable();
        app(AlertEvents::class)->environment($environment, AlertType::EnvironmentDown, 'down:1');
        $this->assertEqualsCanonicalizing(['manager@example.test', 'second@example.test'], AlertDelivery::pluck('recipient')->all());
        $this->put('/settings/alerts', ['events' => ['customer.registered'], 'recipients' => 'ops@example.test'])->assertSessionHasNoErrors();
        app(AlertEvents::class)->environment($environment, AlertType::EnvironmentDown, 'down:2');
        $this->assertSame(3, AlertDelivery::count());
        $this->assertSame(1, AlertDelivery::where('recipient', 'ops@example.test')->count());
        PortalUser::create(['name' => 'Customer', 'email' => 'customer@example.test', 'password' => 'customer-password']);
        $this->assertSame(['ops@example.test'], AlertDelivery::where('type', 'customer.registered')->pluck('recipient')->all());
    }

    /**
     * Let operators opt in to one organisation's site notifications without customer portals or customer owners.
     *
     * @return void
     */
    public function test_operators_subscribe_to_organization_site_notifications_in_settings(): void
    {
        $organization = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $environment = $organization->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site'])
            ->environments()->create(['name' => 'production', 'status' => 'ready']);
        $otherEnvironment = $other->sites()->create(['application' => 'meros', 'title' => 'Other site', 'slug' => 'other-site'])
            ->environments()->create(['name' => 'production', 'status' => 'ready']);
        AlertDelivery::query()->delete();

        $this->get("/organizations/{$organization->id}/settings?section=notifications")->assertOk()
            ->assertSee('Operator notifications')->assertSee('value="start.succeeded"', false)
            ->assertDontSee('Customer notifications')->assertDontSee('value="user.created"', false);
        $this->putJson("/organizations/{$organization->id}/operator-alerts", ['events' => ['user.created'], 'recipients' => 'ops@example.test'])
            ->assertUnprocessable();
        $this->put("/organizations/{$organization->id}/operator-alerts", ['events' => ['start.succeeded'], 'recipients' => 'ops@example.test'])
            ->assertSessionHasNoErrors();

        app(AlertEvents::class)->environment($environment, AlertType::StartSucceeded, 'start:1');
        app(AlertEvents::class)->environment($otherEnvironment, AlertType::StartSucceeded, 'start:2');
        $delivery = AlertDelivery::sole();
        $this->assertSame(['ops@example.test', 'operator', $organization->id], [$delivery->recipient, $delivery->audience, $delivery->organization_id]);
        $this->assertStringEndsWith("/organizations/{$organization->id}/settings?section=notifications#operator-notifications",
            (new AlertMessage($delivery))->content()->with['preferencesUrl']);

        $manager = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'operator-password', 'role' => 'organization_manager']);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->actingAs($manager);
        $this->put("/organizations/{$organization->id}/operator-alerts", ['events' => ['start.succeeded'], 'recipients' => 'operator@example.test'])
            ->assertSessionHasNoErrors();
        $this->put("/organizations/{$other->id}/operator-alerts", ['events' => ['start.succeeded'], 'recipients' => 'operator@example.test'])
            ->assertNotFound();
    }

    /**
     * Hide site notification categories without Web Hosting while keeping existing site selections.
     *
     * @return void
     */
    public function test_site_notification_categories_require_web_hosting(): void
    {
        $this->get('/settings/mail')->assertOk()->assertSeeInOrder(['Users', 'Site Environments', 'Site Operations', 'Site Availability', 'Billing']);
        $this->put('/settings/alerts', ['events' => ['user.created', 'environment.created'], 'recipients' => 'ops@example.test'])->assertSessionHasNoErrors();
        PortalSetting::current()->forceFill(['web_hosting_enabled' => false])->save();
        $this->get('/settings/mail')->assertOk()->assertSee('New user created')->assertSee('Subscription set to end')
            ->assertDontSee('Site Environments')->assertDontSee('Site Operations')->assertDontSee('Site Availability');
        $this->putJson('/settings/alerts', ['events' => ['environment.created'], 'recipients' => 'ops@example.test'])->assertUnprocessable();
        $this->put('/settings/alerts', ['events' => [], 'recipients' => 'ops@example.test'])->assertSessionHasNoErrors();
        $this->assertSame(['environment.created'], AlertRecipientGroup::where('scope', 'operator:portal')->sole()->events);
    }

    /**
     * Capture account creation and explicit password changes, not routine password rehashes.
     *
     * @return void
     */
    public function test_account_alerts_require_super_admin_opt_in_and_successful_password_changes(): void
    {
        $admin = auth('web')->user();
        $this->subscribe($admin, ['user.created', 'user.password_changed']);
        $user = User::create(['name' => 'New account', 'email' => 'new@example.test', 'password' => 'old-password-123', 'role' => 'view_only']);
        $this->assertSame(['user.created'], AlertDelivery::pluck('type')->all());
        $user->forceFill(['password' => 'replacement-password-123'])->save();
        $this->assertSame(1, AlertDelivery::count());
        $this->actingAs($user)->put('/security/password', [
            'current_password' => 'incorrect', 'password' => 'new-password-1234', 'password_confirmation' => 'new-password-1234',
        ])->assertSessionHasErrors('current_password');
        $this->assertSame(1, AlertDelivery::count());
        $this->put('/security/password', [
            'current_password' => 'replacement-password-123', 'password' => 'new-password-1234', 'password_confirmation' => 'new-password-1234',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, AlertDelivery::where('type', 'user.password_changed')->count());
        $this->assertStringNotContainsString('password-123', AlertDelivery::all()->toJson());
    }

    /**
     * Exercise successful and failed lifecycle jobs, deduplication and transaction rollback.
     *
     * @return void
     */
    public function test_environment_and_job_transitions_create_one_scoped_delivery_without_diagnostics(): void
    {
        $admin = auth('web')->user();
        $organization = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $types = array_column(AlertType::environments(), 'value');
        $this->subscribe($admin, $types);
        $this->subscribe($admin, $types, $organization);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $environment = $site->environments()->create(['name' => 'production', 'status' => 'provisioning']);
        $environment->update(['worker_claim_confirmed' => true, 'status' => 'ready']);
        $environment->update(['status_checked_at' => now()]);
        $sync = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'production']);
        $sync->update(['state' => 'running']);
        $sync->update(['state' => 'succeeded']);
        $sync->update(['phase' => 'complete']);
        foreach (['clone', 'restore'] as $kind) {
            $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => $kind, 'environments' => [['name' => 'production']], 'routing' => []]);
            $recovery->update(['state' => 'ready']);
            $failed = SiteRecovery::create(['site_id' => $site->id, 'kind' => $kind, 'environments' => [['name' => 'production']], 'routing' => []]);
            $failed->update(['state' => 'failed', 'error' => 'private worker credential']);
        }
        $backup = SiteBackup::create(['organization_id' => $organization->id, 'site_id' => $site->id,
            'site_slug' => 'example', 'worker_site_slug' => 'example', 'environment' => 'production']);
        $backup->update(['state' => 'ready']);
        DB::beginTransaction();
        $backup->update(['state' => 'failed']);
        DB::rollBack();
        $this->assertSame(0, AlertDelivery::where('type', 'backup.failed')->count());
        $environment->delete();
        $this->assertEqualsCanonicalizing(['environment.created', 'provisioning.succeeded', 'sync.succeeded',
            'clone.succeeded', 'clone.failed', 'restore.succeeded', 'restore.failed', 'backup.succeeded', 'environment.deleted'],
            AlertDelivery::pluck('type')->all());
        $this->assertStringNotContainsString('private worker credential', AlertDelivery::all()->toJson());
        $this->assertSame([$organization->id], AlertDelivery::distinct()->pluck('organization_id')->all());
    }

    /**
     * Ensure exhausted compare-and-set job failure paths also generate error alerts.
     *
     * @return void
     */
    public function test_exhausted_jobs_notify_once_and_do_not_override_new_operation_generations(): void
    {
        $this->subscribe(auth('web')->user(), ['backup.failed', 'sync.failed', 'clone.failed', 'provisioning.failed']);
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $backup = SiteBackup::create(['site_id' => $site->id, 'site_slug' => 'example', 'worker_site_slug' => 'example', 'environment' => 'production']);
        (new RunSiteBackup($backup->id))->failed(null);
        (new RunSiteBackup($backup->id))->failed(null);
        $sync = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'production']);
        (new RunSiteEnvironmentSync($sync->id))->failed(null);
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'clone', 'environments' => [], 'routing' => [], 'operation_generation' => 2]);
        (new RunSiteRecovery($recovery->id, 1))->failed(null);
        $this->assertSame(0, AlertDelivery::where('type', 'clone.failed')->count());
        (new RunSiteRecovery($recovery->id, 2))->failed(null);
        $environment = $site->environments()->create(['name' => 'production', 'status' => 'provisioning']);
        $environment->update(['status' => 'failed']);
        $this->assertEqualsCanonicalizing(['backup.failed', 'sync.failed', 'clone.failed', 'provisioning.failed'], AlertDelivery::pluck('type')->all());
    }

    /**
     * Alert on confirmed start/stop results and rejected or uncertain requests.
     *
     * @return void
     */
    public function test_start_stop_alerts_follow_operations_not_polling(): void
    {
        $types = ['start.succeeded', 'start.failed', 'stop.succeeded', 'stop.failed'];
        $organization = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $this->subscribe(auth('web')->user(), $types, $organization);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example.test', 'token' => str_repeat('w', 40)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18082, 'url' => 'http://localhost:18082', 'status' => 'stopped']);
        $response = ['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 18082, 'url' => $environment->url, 'environment' => 'production'];
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push($response + ['status' => 'ready'])
            ->push($response + ['status' => 'stopped'])
            ->push(['error' => 'synthetic-private-worker-diagnostic'], 500)
            ->push(['error' => 'synthetic-private-worker-diagnostic'], 500)
            ->push($response + ['status' => 'ready'])
            ->push(['error' => 'insufficient_resources'], 409);
        $path = "/organizations/{$organization->id}/sites/{$site->id}/environments/{$environment->id}/lifecycle";
        $expected = [];
        foreach ([
            ['start', true], ['stop', true], ['start', false], ['stop', false],
            ['stop', false], ['start', false],
        ] as [$action, $succeeded]) {
            $environment->refresh()->update(['status' => $action === 'start' ? 'stopped' : 'ready', 'worker_action_pending' => null]);
            $result = $this->post($path, ['action' => $action])->assertRedirect();
            $succeeded ? $result->assertSessionHasNoErrors() : $result->assertSessionHasErrors();
            $expected[] = $action.($succeeded ? '.succeeded' : '.failed');
            $this->assertEqualsCanonicalizing($expected, AlertDelivery::pluck('type')->all());
            $environment->refresh()->update(['status_checked_at' => now()]);
            $this->assertSame(count($expected), AlertDelivery::count());
            $this->flushSession();
            $this->withSession(['auth.password_confirmed_at' => time()]);
        }
        $this->assertStringNotContainsString('synthetic-private-worker-diagnostic', AlertDelivery::all()->toJson());
    }

    /**
     * Cancel queued messages after opt-out, reassignment, demotion or an email change.
     *
     * @return void
     */
    public function test_delivery_rechecks_preferences_roles_recipient_and_organization_access(): void
    {
        $organization = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $user = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'operator-password', 'role' => 'organization_manager']);
        $assignment = $user->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->subscribe($user, ['environment.created']);
        $other->sites()->create(['application' => 'meros', 'slug' => 'other', 'title' => 'Other'])->environments()->create(['name' => 'production', 'status' => 'provisioning']);
        $this->assertSame(0, AlertDelivery::count());
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'production', 'status' => 'provisioning']);
        $delivery = AlertDelivery::sole();
        $lease = $this->lease($delivery);
        $assignment->delete();
        app(AlertDeliveries::class)->send($delivery->id, $lease);
        $this->assertSame('cancelled', $delivery->fresh()->state);
        $user->organizationAssignments()->create(['organization_id' => $organization->id]);
        foreach (['staging' => 'opt_out', 'development' => 'email_changed'] as $name => $change) {
            $this->subscribe($user, ['environment.created']);
            $site->environments()->create(['name' => $name, 'status' => 'provisioning']);
            $delivery = AlertDelivery::where('state', 'pending')->sole();
            $lease = $this->lease($delivery);
            if ($change === 'opt_out') {
                $this->subscribe($user, []);
            } else {
                $user->update(['email' => 'changed@example.test']);
            }
            app(AlertDeliveries::class)->send($delivery->id, $lease);
            $this->assertSame('cancelled', $delivery->fresh()->state);
        }
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());

        $admin = auth('web')->user();
        $this->subscribe($admin, ['user.created']);
        User::create(['name' => 'Another', 'email' => 'another@example.test', 'password' => 'another-password', 'role' => 'view_only']);
        $accountDelivery = AlertDelivery::where('type', 'user.created')->sole();
        $lease = $this->lease($accountDelivery);
        $admin->update(['role' => 'view_only']);
        app(AlertDeliveries::class)->send($accountDelivery->id, $lease);
        $this->assertSame('cancelled', $accountDelivery->fresh()->state);
    }

    /**
     * Process an actual database-queued message with Laravel's local array transport.
     *
     * @return void
     */
    public function test_durable_dispatch_sends_a_rendered_email_and_repeated_delivery_is_ignored(): void
    {
        PortalSetting::create(['id' => 1, 'portal_name' => 'Branded portal']);
        Schema::create('jobs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        config(['queue.connections.database.connection' => 'testing', 'queue.connections.database.table' => 'jobs']);
        $this->subscribe(auth('web')->user(), ['environment.created']);
        Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example'])->environments()->create(['name' => 'production', 'status' => 'provisioning']);
        $this->assertSame(1, app(AlertDeliveries::class)->dispatchDue());
        $this->assertSame(0, app(AlertDeliveries::class)->dispatchDue());
        $delivery = AlertDelivery::sole();
        $lease = $delivery->lease;
        $job = Queue::connection('database')->pop('default');
        $this->assertNotNull($job);
        app('queue.worker')->process('database', $job, new WorkerOptions(maxTries: 1, timeout: 60));
        $this->assertSame('sent', $delivery->fresh()->state);
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $message = $messages->first()->getOriginalMessage();
        $this->assertSame('Branded portal', $message->getFrom()[0]->getName());
        $this->assertSame(config('mail.from.address'), $message->getFrom()[0]->getAddress());
        $this->assertSame('manager@example.test', $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('New environment created', $message->getSubject());
        $this->assertStringContainsString('Example', $message->getHtmlBody());
        $this->assertStringContainsString('production', $message->getTextBody());
        $this->assertMatchesRegularExpression('/Site: Example\s*<\/p>\s*<p\b[^>]*>Environment: production\s*<\/p>\s*<p\b[^>]*>Occurred at:/', $message->getHtmlBody());
        $this->assertMatchesRegularExpression('/Site: Example\s+Environment: production\s+Occurred at:/', $message->getTextBody());
        $this->get('/logs?view=mail&q='.$delivery->id)->assertOk()->assertSee($message->getSubject())
            ->assertSee('Email queued')->assertSee('Email triggered')->assertSee('Processed by mailer');
        (new SendAlert($delivery->id, $lease))->handle();
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertStringContainsString('Manage email notifications', (new AlertMessage($delivery))->render());
    }

    public function test_alert_mail_renders_in_the_portal_locale_without_leaking_it(): void
    {
        PortalSetting::current()->forceFill(['id' => 1, 'locale' => 'en_US'])->saveOrFail();
        $delivery = new AlertDelivery([
            'type' => AlertType::OrganizationUserCreated->value,
            'context' => ['account' => 'Customer', 'account_email' => 'customer@example.test', 'occurred_at' => now()->toIso8601String()],
        ]);
        $mail = new AlertMessage($delivery);

        $this->assertStringContainsString('New organization user', $mail->envelope()->subject);
        $this->assertStringContainsString('New organization user', $mail->render());
        $this->assertSame('en', app()->getLocale());
    }

    /**
     * Send alerts through Cloudflare while leaving the application's mailer untouched.
     *
     * @return void
     */
    public function test_cloudflare_alert_transport_uses_configured_sender_and_preserves_mail_events(): void
    {
        PortalSetting::create(['id' => 1, 'portal_name' => 'Branded portal', 'operator_mailer' => 'cloudflare', 'operator_mail_from' => 'alerts@example.test']);
        Http::preventStrayRequests();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'message_id' => '<example@example.test>', 'delivered' => [], 'queued' => ['manager@example.test'],
            'permanent_bounces' => [], 'suppressed_recipients' => [],
        ]])]);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'synthetic-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32), 'domains_enabled' => false, 'storage_enabled' => false]]);
        $this->subscribe(auth('web')->user(), ['environment.created']);
        Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example'])->environments()->create(['name' => 'production', 'status' => 'provisioning']);
        $delivery = AlertDelivery::sole();
        app(AlertDeliveries::class)->send($delivery->id, $this->lease($delivery));
        $this->assertSame('sent', $delivery->fresh()->state);
        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/accounts/'.str_repeat('a', 32).'/email/sending/send_raw'
                && $request->hasHeader('Authorization', 'Bearer synthetic-token')
                && $request['from'] === 'alerts@example.test'
                && $request['recipients'] === ['manager@example.test']
                && preg_match('/^From: "?Branded portal"? <alerts@example\.test>/m', $request['mime_message']) === 1
                && str_contains($request['mime_message'], 'New environment created');
        });
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        $this->get('/logs?view=mail&q='.$delivery->id)->assertOk()->assertSee('Email triggered')->assertSee('Processed by mailer');
    }

    /**
     * Route customer-facing messages through the independent Cloudflare sender.
     *
     * @return void
     */
    public function test_cloudflare_customer_sender_delivers_invites_verification_and_password_resets(): void
    {
        PortalSetting::create(['portal_name' => 'Branded portal', 'customer_mailer' => 'cloudflare', 'customer_mail_from' => 'customers@example.test'])
            ->forceFill(['customer_portals_enabled' => true])->saveOrFail();
        FeatureConfiguration::create(['feature' => 'aeris.customer-services', 'scope_key' => 'operator',
            'settings' => ['self_registration' => true]]);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'credentials' => ['token' => 'synthetic-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32)]]);
        Http::fake(fn ($request) => Http::response(['success' => true, 'result' => [
            'message_id' => '<example@example.test>', 'delivered' => [], 'queued' => $request['recipients'],
            'permanent_bounces' => [], 'suppressed_recipients' => [],
        ]]));
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->post("/organizations/{$organization->id}/users", ['email' => 'invited@example.test', 'role' => 'owner'])->assertRedirect()->assertSessionHasNoErrors();
        $invitation = PortalInvitation::firstOrFail();
        $this->post("/organizations/{$organization->id}/users/invitations/{$invitation->id}/resend")->assertSessionHasNoErrors();
        $this->post('/c/register', ['name' => 'Customer', 'email' => 'customer@example.test',
            'password' => 'customer-password', 'password_confirmation' => 'customer-password'])->assertRedirect('/c/verify-email')->assertSessionHasNoErrors();
        $this->post('/c/forgot-password', ['email' => 'customer@example.test'])->assertRedirect()->assertSessionHasNoErrors();

        Http::assertSentCount(4);
        foreach (['Customer organization invitation', 'Verify your customer account', 'Reset your customer portal password'] as $subject) {
            Http::assertSent(fn ($request) => $request['from'] === 'customers@example.test'
                && preg_match('/^From: "?Branded portal"? <customers@example\.test>/m', $request['mime_message']) === 1
                && str_contains($request['mime_message'], $subject));
        }
        Http::assertSent(fn ($request) => $request['recipients'] === ['invited@example.test']
            && preg_match('/^To: invited@example\.test/m', $request['mime_message']) === 1
            && str_contains($request['mime_message'], 'Customer organization invitation'));
        Http::assertSent(fn ($request) => $request['recipients'] === ['customer@example.test']
            && preg_match('/^To: customer@example\.test/m', $request['mime_message']) === 1
            && str_contains($request['mime_message'], 'Reset your customer portal password'));
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    /**
     * Surface customer transport failures without falling back to Laravel's mailer.
     *
     * @return void
     */
    public function test_cloudflare_customer_failures_do_not_fall_back(): void
    {
        PortalSetting::create(['portal_name' => 'Aeris', 'customer_mailer' => 'cloudflare', 'customer_mail_from' => 'customers@example.test'])->forceFill(['customer_portals_enabled' => true])->saveOrFail();
        FeatureConfiguration::create(['feature' => 'aeris.customer-services', 'scope_key' => 'operator',
            'settings' => ['self_registration' => true]]);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'credentials' => ['token' => 'synthetic-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32)]]);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'message_id' => '<example@example.test>', 'delivered' => [], 'queued' => [],
            'permanent_bounces' => [], 'suppressed_recipients' => [],
        ]])]);
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->post("/organizations/{$organization->id}/users", ['email' => 'invited@example.test', 'role' => 'owner'])
            ->assertSessionHasErrors('email');
        $this->post('/c/register', ['name' => 'Customer', 'email' => 'customer@example.test',
            'password' => 'customer-password', 'password_confirmation' => 'customer-password'])
            ->assertSessionHasErrors('email');
        $this->post('/c/forgot-password', ['email' => 'customer@example.test'])->assertSessionHasErrors('email');
        Http::assertSentCount(3);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    /**
     * Send a test through the saved sender with its From identity, and report an unavailable sender without falling back.
     *
     * @return void
     */
    public function test_mail_settings_test_uses_audience_identity_and_reports_unavailable_senders(): void
    {
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris',
            'operator_mail_from' => 'ops@example.test', 'operator_mail_from_name' => 'Ops Team']);
        $this->post('/settings/mail/test', ['audience' => 'operator'])->assertRedirect('/settings/mail')->assertSessionHasNoErrors();
        $message = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('"Ops Team" <ops@example.test>', $message->getFrom()[0]->toString());
        $this->assertSame(User::firstOrFail()->email, $message->getTo()[0]->getAddress());

        PortalSetting::current()->forceFill(['operator_mailer' => 'cloudflare'])->saveOrFail();
        $this->get('/settings/mail')->assertOk()->assertSee(e(Copy::text('messages.mail.sender-unavailable', ['sender' => 'Cloudflare Email Service'])), false);
        $this->post('/settings/mail/test', ['audience' => 'operator'])->assertSessionHasErrors('operator_test');
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
    }

    /**
     * Keep customer mail on the configured Laravel driver when only operator mail uses Cloudflare.
     *
     * @return void
     */
    public function test_customer_mail_uses_default_driver_when_cloudflare_customer_sending_is_disabled(): void
    {
        PortalSetting::create(['portal_name' => 'Aeris', 'operator_mailer' => 'cloudflare', 'operator_mail_from' => 'alerts@example.test'])->forceFill(['customer_portals_enabled' => true])->saveOrFail();
        FeatureConfiguration::create(['feature' => 'aeris.customer-services', 'scope_key' => 'operator',
            'settings' => ['self_registration' => true]]);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'credentials' => ['token' => 'synthetic-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32)]]);
        Http::preventStrayRequests();
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->post("/organizations/{$organization->id}/users", ['email' => 'invited@example.test', 'role' => 'owner'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/c/register', ['name' => 'Customer', 'email' => 'customer@example.test',
            'password' => 'customer-password', 'password_confirmation' => 'customer-password'])
            ->assertRedirect('/c/verify-email')->assertSessionHasNoErrors();
        $this->post('/c/forgot-password', ['email' => 'customer@example.test'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertCount(3, Mail::mailer()->getSymfonyTransport()->messages());
        Http::assertNothingSent();
    }

    /**
     * Brand ordinary mail at send time without changing sender addresses or drivers.
     *
     * @return void
     */
    public function test_mail_sender_name_uses_current_portal_branding(): void
    {
        config(['aeris.name' => 'Default portal']);
        Mail::raw('First message', fn ($message) => $message->to('recipient@example.test')->subject('First'));
        $settings = PortalSetting::create(['id' => 1, 'portal_name' => 'Saved portal']);
        Mail::raw('Second message', fn ($message) => $message->to('recipient@example.test')
            ->from('custom@example.test', 'Old name')->subject('Second'));
        $settings->update(['portal_name' => 'Renamed portal']);
        Mail::raw('Third message', fn ($message) => $message->to('recipient@example.test')->subject('Third'));
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(3, $messages);
        foreach (['Default portal', 'Saved portal', 'Renamed portal'] as $index => $name) {
            $message = $messages[$index]->getOriginalMessage();
            $this->assertSame($name, $message->getFrom()[0]->getName());
            $this->assertSame($index === 1 ? 'custom@example.test' : config('mail.from.address'),
                $message->getFrom()[0]->getAddress());
            $this->assertSame('recipient@example.test', $message->getTo()[0]->getAddress());
        }
    }

    /**
     * Do not acknowledge rejected, suppressed, malformed or unreachable Cloudflare submissions.
     *
     * @return void
     */
    public function test_cloudflare_alert_failures_are_retried_without_falling_back(): void
    {
        Http::preventStrayRequests();
        Log::spy();
        PortalSetting::create(['id' => 1, 'portal_name' => 'Aeris', 'operator_mailer' => 'cloudflare', 'operator_mail_from' => 'alerts@example.test']);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'synthetic-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32)]]);
        $this->subscribe(auth('web')->user(), ['environment.created']);
        Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example'])->environments()->create(['name' => 'production', 'status' => 'provisioning']);
        $delivery = AlertDelivery::sole();
        $responses = [
            ['success' => false, 'result' => null, 'errors' => [['message' => 'email.sending.error.email.sender_not_configured']]],
            ['success' => true, 'result' => ['message_id' => 'id', 'delivered' => [], 'queued' => [],
                'permanent_bounces' => [], 'suppressed_recipients' => ['manager@example.test']]],
            ['success' => true, 'result' => ['message_id' => 'id', 'delivered' => [[]], 'queued' => [],
                'permanent_bounces' => [], 'suppressed_recipients' => []]],
        ];
        $requestCount = 0;
        Http::fake(function () use ($responses, &$requestCount) {
            $attempt = $requestCount++;
            if ($attempt === count($responses)) {
                throw new ConnectionException('synthetic private diagnostic');
            }

            return Http::response($responses[$attempt]);
        });
        for ($attempt = 0; $attempt < 4; $attempt++) {
            app(AlertDeliveries::class)->send($delivery->id, $this->lease($delivery->fresh()));
            $this->assertSame('pending', $delivery->fresh()->state);
        }
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertSame(4, $requestCount);
        $this->assertSame(4, $delivery->fresh()->attempts);
        $this->assertStringNotContainsString('synthetic private diagnostic', $delivery->fresh()->error);
        Log::shouldHaveReceived('warning')->with('Cloudflare email submission failed.', [
            'http_status' => 200, 'reason' => 'email.sending.error.email.sender_not_configured',
            'suppressed' => false, 'bounced' => false,
        ])->once();
    }

    /**
     * Keep user-controlled names literal instead of interpreting email links or images.
     *
     * @return void
     */
    public function test_email_names_cannot_inject_markdown_links_images_or_extra_paragraphs(): void
    {
        $this->subscribe(auth('web')->user(), ['environment.created']);
        $title = "Example [external](https://untrusted.example.test) ![pixel](https://untrusted.example.test/pixel) & Co\n\n# Injected";
        Site::create(['application' => 'meros', 'slug' => 'example', 'title' => $title])->environments()->create(['name' => 'production', 'status' => 'provisioning']);
        $html = (new AlertMessage(AlertDelivery::sole()))->render();
        $this->assertStringNotContainsString('href="https://untrusted.example.test', $html);
        $this->assertStringNotContainsString('src="https://untrusted.example.test', $html);
        $document = new \DOMDocument;
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertStringContainsString(str_replace("\n", ' ', $title), $document->textContent);
    }

    /**
     * Preserve the environment snapshot when its parent is deleted in the same transaction.
     *
     * @return void
     */
    public function test_environment_alert_survives_parent_deletion_and_rolls_back_with_it(): void
    {
        $this->subscribe(auth('web')->user(), ['environment.deleted']);
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'production', 'status' => 'ready']);
        $delete = function () use ($site): void {
            $current = Site::findOrFail($site->id);
            $current->environments()->sole()->delete();
            $current->delete();
        };
        DB::beginTransaction();
        $delete();
        $this->assertSame(1, AlertDelivery::count());
        DB::rollBack();
        $this->assertSame(0, AlertDelivery::count());
        DB::transaction($delete);
        $delivery = AlertDelivery::sole();
        $this->assertSame('environment.deleted', $delivery->type);
        $this->assertSame('Example', $delivery->context['site']);
        $this->assertSame('production', $delivery->context['environment']);
    }

    /**
     * Retry transport failures with backoff and reject stale/duplicate queued leases.
     *
     * @return void
     */
    public function test_transport_failure_and_expired_dispatch_are_recoverable_without_secret_logging(): void
    {
        $this->subscribe(auth('web')->user(), ['environment.created']);
        Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example'])->environments()->create(['name' => 'production', 'status' => 'provisioning']);
        $delivery = AlertDelivery::sole();
        $lease = $this->lease($delivery);
        Event::listen(MessageSending::class, function (): void {
            throw new TransportException('synthetic-secret-transport-password');
        });
        app(AlertDeliveries::class)->send($delivery->id, $lease);
        $delivery->refresh();
        $this->assertSame('pending', $delivery->state);
        $this->assertSame(1, $delivery->attempts);
        $this->assertTrue($delivery->next_attempt_at->isFuture());
        $this->assertStringNotContainsString('synthetic-secret', $delivery->toJson());
        $this->get('/logs?view=mail&q='.$delivery->id)->assertOk()
            ->assertSee('New environment created')->assertSee('Email failed');
        $delivery->update(['lease' => (string) Str::uuid(), 'leased_until' => now()->subMinute(), 'next_attempt_at' => now()->subMinute()]);
        Bus::fake([SendAlert::class]);
        $this->assertSame(1, app(AlertDeliveries::class)->dispatchDue());
        Bus::assertDispatched(SendAlert::class);
        app(AlertDeliveries::class)->send($delivery->id, $lease);
        $this->assertSame(1, $delivery->fresh()->attempts);
    }
}
