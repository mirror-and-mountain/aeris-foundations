<?php

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\CustomerPortal\Services\StripeRequestFailed;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\PortalLogs;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class PortalLogsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Audit searchable subjects and recipients without recording message bodies or shared context.
     *
     * @return void
     */
    public function test_mail_tab_records_searchable_subjects_and_recipients_without_message_bodies(): void
    {
        config(['logging.channels.aeris-mail' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/aeris-mail.log'],
            'logging.channels.mail-body-test' => ['driver' => 'null'],
            'mail.mailers.log' => ['transport' => 'log', 'channel' => 'mail-body-test']]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/logs?view=mail')->assertOk()->assertSee('No entries found')->assertSee('Mail</a>', false)->assertDontSee('Simple</a>', false);
        Log::shareContext(['token' => 'synthetic-private-log-context']);
        foreach (['log', 'array'] as $mailer) {
            Mail::mailer($mailer)->raw('synthetic-private-message-body', function ($message) use ($mailer): void {
                $message->to($mailer.'@example.test')->cc('copy@example.test')->bcc('blind@example.test')
                    ->subject('Preview alert for '.$mailer.' <check>');
            });
        }
        $response = $this->get('/logs?view=mail')->assertOk()->assertSee('Email triggered')
            ->assertSee('Processed by mailer')->assertSee('log@example.test')->assertSee('array@example.test')
            ->assertSee('copy@example.test')->assertSee('blind@example.test')
            ->assertDontSee('synthetic-private-message-body')->assertDontSee('synthetic-private-log-context')
            ->assertSee('Preview alert for log <check>')->assertSee('Preview alert for array <check>')
            ->assertDontSee('<check>', false)->assertSee('Recipient')->assertSee('Subject');
        $this->assertSame(2, substr_count($response->getContent(), '<td>Email triggered</td>'));
        $this->get('/logs?view=mail&q=array@example.test')->assertOk()->assertSee('array@example.test')->assertDontSee('log@example.test');
        $this->get('/logs?view=mail&q=Preview%20alert%20for%20array')->assertOk()
            ->assertSee('array@example.test')->assertDontSee('log@example.test');
        Log::flushSharedContext();
    }

    /**
     * Stripe calls are logged with status and request IDs but no secrets, and only while Customer Portals is enabled.
     *
     * @return void
     */
    public function test_stripe_tab_records_api_calls_only_when_customer_portals_are_enabled(): void
    {
        config(['logging.channels.aeris-stripe' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/aeris-stripe.log']]);
        Integration::create(['provider' => 'stripe', 'enabled' => true,
            'credentials' => ['secret_key' => 'sk_test_secretvalue', 'webhook_secret' => 'whsec_123'], 'settings' => []]);
        Http::fake(['api.stripe.com/v1/products/prod_ok' => Http::response(['id' => 'prod_ok'], 200, ['Request-Id' => 'req_good']),
            'api.stripe.com/*' => Http::response(['error' => ['code' => 'parameter_unknown', 'message' => 'Received unknown parameter']], 400, ['Request-Id' => 'req_bad'])]);
        $stripe = app(Stripe::class);
        $stripe->request('GET', '/products/prod_ok');
        try {
            $stripe->request('POST', '/subscriptions', ['card' => '4242424242424242']);
        } catch (StripeRequestFailed) {
        }
        $this->withSession(['auth.password_confirmed_at' => time()]);
        file_put_contents($this->fixture.'/logs/portal.log', '');
        $this->get('/logs?view=verbose&channel=portal')->assertOk()->assertDontSee('Stripe</a>', false)->assertDontSee('value="aeris-stripe"', false);
        PortalSetting::current()->forceFill(['customer_portals_enabled' => true])->save();
        $this->get('/logs?view=stripe')->assertOk()->assertSee('Stripe</a>', false)
            ->assertSee('Stripe GET /products/prod_ok — 200')->assertSee('req_good')
            ->assertSee('Stripe POST /subscriptions — 400')->assertSee('parameter_unknown Received unknown parameter')
            ->assertDontSee('sk_test_secretvalue')->assertDontSee('4242424242424242');
    }

    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = getcwd().'/tests/.portal-log-fixtures-'.getmypid();
        (new Filesystem)->ensureDirectoryExists($this->fixture.'/logs');
        $this->app->useStoragePath($this->fixture);
        config(['services.aeris_worker.local_portal_enabled' => true]);
        config(['logging.channels' => [
            'portal' => ['driver' => 'single', 'path' => $this->fixture.'/logs/portal.log'],
            'daily' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/daily.log'],
            'remote' => ['driver' => 'syslog'],
            'deprecations' => ['driver' => 'null'],
        ]]);
        $this->signInManager();
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->fixture);
        parent::tearDown();
    }

    public function test_logs_require_superadmin_and_password_confirmation(): void
    {
        $this->get('/logs')->assertRedirect('/confirm-password');
        file_put_contents($this->fixture.'/logs/portal.log', '');
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/logs')->assertOk()
            ->assertSee('href="#icon-logs"', false)->assertSee('aria-current="page"', false)
            ->assertSee('action="http://localhost/logs"', false);
        foreach ([PortalRole::OrganizationManager, PortalRole::ViewOnly] as $role) {
            auth('web')->user()->update(['role' => $role]);
            $this->withSession(['auth.password_confirmed_at' => time()])->get('/logs')->assertForbidden();
        }
        auth('web')->logout();
        $this->get('/logs')->assertRedirect('/login');
    }

    public function test_filters_multiline_escaping_and_redaction_before_search(): void
    {
        file_put_contents($this->fixture.'/logs/portal.log',
            "[2026-12-01 10:00:00] local.INFO: first\n[2026-12-02 11:00:00] local.test.ERROR: <script>broken</script> password=synthetic-password\n".
            "Authorization: Bearer synthetic-auth\nCookie: session=synthetic-cookie\n".
            "{\"access_token\":\"synthetic-token\"} https://user:synthetic-url@example.test/\n".
            "-----BEGIN PRIVATE KEY-----\nsynthetic-private\n-----END PRIVATE KEY-----\nstack trace line\n");
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/logs?severity=ERROR&from=2026-12-02&to=2026-12-02&q=broken')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('&lt;script&gt;broken&lt;/script&gt;', false)->assertSee('stack trace line')
            ->assertSee('[REDACTED]')->assertDontSee('synthetic-password')->assertDontSee('synthetic-auth')
            ->assertDontSee('synthetic-cookie')->assertDontSee('synthetic-token')->assertDontSee('synthetic-url')
            ->assertDontSee('synthetic-private')->assertDontSee('local.INFO: first')
            ->assertDontSee('value="remote"', false);
        $this->get('/logs?q=synthetic-password')->assertOk()->assertSee('No entries found');
        $this->get('/logs?severity=INFO')->assertSee('local.INFO: first')->assertDontSee('stack trace line');
        $this->get('/logs?to=2026-12-01')->assertOk()->assertSee('local.INFO: first')->assertDontSee('stack trace line');
        $this->get('/logs?from=2026-12-02')->assertOk()->assertSee('stack trace line')->assertDontSee('local.INFO: first');
        $this->getJson('/logs?channel=../portal')->assertUnprocessable();
        $this->getJson('/logs?severity=INVALID')->assertUnprocessable();
        $this->getJson('/logs?from=2026-12-03&to=2026-12-02')->assertUnprocessable();
    }

    public function test_bounded_file_and_entry_windows_are_announced(): void
    {
        $path = $this->fixture.'/logs/portal.log';
        file_put_contents($path, '[2026-12-01 00:00:00] local.INFO: '.str_repeat('x', PortalLogs::BYTES_PER_FILE)."\n".
            "[2026-12-02 00:00:00] local.ERROR: recent\n");
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/logs')->assertOk()->assertSee('Partial window')->assertSee('recent');
        file_put_contents($path, str_repeat("[2026-12-02 00:00:00] local.INFO: entry\n", 101));
        $response = $this->get('/logs')->assertOk()->assertSee('Partial window');
        $this->assertSame(100, substr_count($response->getContent(), 'local.INFO: entry'));
    }

    public function test_operations_channel_is_default_and_entries_use_a_shared_inspection_dialog(): void
    {
        config(['logging.channels.aeris-operations' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/aeris-operations.log']]);
        file_put_contents($this->fixture.'/logs/aeris-operations-2026-12-01.log',
            "[2026-12-01 10:00:00] local.INFO: Portal operation {\"event\":\"started\",\"operation\":\"backup\",\"site_id\":17,\"worker_id\":23}\n");
        file_put_contents($this->fixture.'/logs/portal.log', "[2026-12-01 10:00:00] local.ERROR: unrelated\n");
        $response = $this->withSession(['auth.password_confirmed_at' => time()])->get('/logs')
            ->assertOk()->assertSee('Simple</a>', false)
            ->assertSee('<table class="data-table">', false)->assertSee('Backup — Started')
            ->assertSee('Site #17')->assertSee('Worker #23')
            ->assertSee('data-entry=', false)->assertSee('textContent = $el.dataset.entry', false)
            ->assertSee('aria-labelledby="inspect-log-heading"', false)
            ->assertSee('x-on:keydown.escape.capture.stop.prevent="$refs.inspectLog.close()"', false)->assertDontSee('<details>', false)
            ->assertDontSee('unrelated');
        $this->assertSame(1, substr_count($response->getContent(), 'aria-labelledby="inspect-log-heading"'));
        $this->get('/logs?view=verbose')->assertOk()->assertSee('value="aeris-operations" selected', false)
            ->assertSee('backup — started');
    }

    public function test_simple_view_filters_rpc_and_phase_noise_before_the_entry_limit(): void
    {
        config(['logging.channels.aeris-operations' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/aeris-operations.log']]);
        $path = $this->fixture.'/logs/aeris-operations-2026-12-01.log';
        file_put_contents($path,
            "[2026-12-01 10:00:00] local.INFO: Portal operation {\"event\":\"started\",\"operation\":\"provisioning\",\"site_id\":17}\n".
            "[2026-12-01 10:01:00] local.WARNING: Portal operation {\"event\":\"failed\",\"operation\":\"provisioning\",\"site_id\":17}\n".
            str_repeat("[2026-12-01 10:02:00] local.INFO: Portal operation {\"event\":\"succeeded\",\"operation\":\"worker_rpc\",\"method\":\"GET\",\"path\":\"/v1/worker\"}\n", 101).
            "[2026-12-01 10:03:00] local.INFO: Portal operation {\"event\":\"phase\",\"operation\":\"sync\",\"phase\":\"exporting\"}\n");
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/logs')->assertOk()->assertSee('Environment provisioning — Started')
            ->assertSee('Environment provisioning — Failed')->assertDontSee('GET /v1/worker')
            ->assertDontSee('sync — phase')->assertDontSee('Partial window');
        $this->get('/logs?view=verbose')->assertOk()->assertSee('GET /v1/worker')
            ->assertSee('sync — phase')->assertSee('Partial window');
        $this->get('/logs?view=simple&severity=WARNING')->assertOk()->assertSee('Environment provisioning — Failed')
            ->assertDontSee('Environment provisioning — Started');
        $this->getJson('/logs?view=invalid')->assertUnprocessable();
    }

    public function test_other_channels_remain_selectable_if_operations_log_is_unavailable(): void
    {
        config(['logging.channels.aeris-operations' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/aeris-operations.log']]);
        file_put_contents($this->fixture.'/logs/portal.log', "[2026-12-01 10:00:00] local.INFO: available\n");
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/logs')->assertStatus(503)->assertSee('Logs unavailable')->assertSee('value="portal"', false);
        $this->get('/logs?channel=portal')->assertOk()->assertSee('available');
    }

    public function test_daily_files_empty_and_unavailable_channels_are_explicit(): void
    {
        for ($day = 1; $day <= 6; $day++) {
            file_put_contents($this->fixture.'/logs/daily-2026-12-0'.$day.'.log', "[2026-12-0$day 00:00:00] local.INFO: day$day\n");
        }
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/logs?channel=daily')->assertOk()->assertSee('Partial window')->assertSee('day6')->assertDontSee('day1');
        file_put_contents($this->fixture.'/logs/portal.log', '');
        $this->get('/logs')->assertOk()->assertSee('No entries found');
        unlink($this->fixture.'/logs/portal.log');
        $this->get('/logs')->assertStatus(503)->assertSee('Logs unavailable');
        config(['logging.channels' => ['remote' => ['driver' => 'syslog'], 'deprecations' => ['driver' => 'null']]]);
        $this->get('/logs')->assertOk()->assertSee('No supported local');
    }

    public function test_unsafe_paths_and_unreadable_or_unsupported_files_fail_explicitly(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
        file_put_contents($this->fixture.'/outside.log', "[2026-12-01 00:00:00] local.INFO: outside\n");
        symlink($this->fixture.'/outside.log', $this->fixture.'/logs/portal.log');
        $this->get('/logs')->assertStatus(503)->assertDontSee('local.INFO: outside');
        unlink($this->fixture.'/logs/portal.log');
        config(['logging.channels.portal.path' => $this->fixture.'/logs/../outside.log']);
        $this->get('/logs')->assertStatus(503);
        symlink($this->fixture, $this->fixture.'/logs/link');
        config(['logging.channels.portal.path' => $this->fixture.'/logs/link/outside.log']);
        $this->get('/logs')->assertStatus(503)->assertDontSee('local.INFO: outside');
        unlink($this->fixture.'/logs/link');
        config(['logging.channels.portal.path' => $this->fixture.'/logs/portal.log']);
        file_put_contents($this->fixture.'/logs/portal.log', 'unsupported format');
        $this->get('/logs')->assertStatus(503)->assertSee('unsupported or incomplete format');
        chmod($this->fixture.'/logs/portal.log', 0000);
        $this->get('/logs')->assertStatus(503)->assertSee('could not be opened');
        chmod($this->fixture.'/logs/portal.log', 0600);
        config(['logging.channels.portal.formatter' => 'custom']);
        $this->get('/logs')->assertStatus(503)->assertSee('unsupported custom format');
    }
}
