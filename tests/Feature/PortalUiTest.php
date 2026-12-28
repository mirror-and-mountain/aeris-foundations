<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class PortalUiTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Authenticate without allowing worker or provider requests.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config(['services.aeris_worker.local_portal_enabled' => true]);
        Http::preventStrayRequests();
    }

    /**
     * Link the site breadcrumb back to the organization's services page.
     *
     * @return void
     */
    public function test_site_breadcrumb_links_to_organization_services(): void
    {
        $site = $this->site();
        $url = route('organizations.show', $site->organization_id);

        $this->get(route('organizations.sites.show', [$site->organization_id, $site->id]))->assertOk()
            ->assertSee('<nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.$url.'">Site owner</a> / <a href="'.$url.'">Sites</a> / <span aria-current="page">Example</span></nav>', false);
    }

    /**
     * Present assignment rows with labelled actions and only unassigned choices.
     *
     * @return void
     */
    public function test_user_organization_assignments_use_a_table_and_exclude_assigned_options(): void
    {
        $user = User::create(['name' => 'Assigned manager', 'email' => 'assigned@example.test', 'password' => 'example-password', 'role' => 'organization_manager']);
        $assigned = Organization::create(['name' => 'Assigned organization', 'slug' => 'assigned']);
        $available = Organization::create(['name' => 'Available organization', 'slug' => 'available']);
        $assignment = $user->organizationAssignments()->create(['organization_id' => $assigned->id]);
        $page = $this->get('/users/'.$user->id.'/edit')->assertOk();
        $xpath = $this->document($page->getContent());
        $this->assertSame(1, $xpath->query('//table[@aria-label="Assigned organizations"]/tbody/tr')->length);
        $this->assertSame(1, $xpath->query('//button[@aria-label="Remove assignment to Assigned organization"]')->length);
        $this->assertSame(0, $xpath->query('//select[@id="assign-organization"]/option[@value="'.$assigned->id.'"]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="assign-organization"]/option[@value="'.$available->id.'"]')->length);
        $page->assertSee(route('management.users.unassign', [$user->id, $assignment->id]), false);
    }

    /**
     * Group compact environment rows under one site heading and review link.
     *
     * @return void
     */
    public function test_organization_sites_group_environment_subrows_without_duplicate_review_notices(): void
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $site->organization()->associate($organization)->save();
        $site->developmentEnvironment->update(['worker_action_pending' => 'backup']);
        $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'worker_claim_confirmed' => true, 'worker_action_pending' => 'backup', 'status' => 'stopped',
            'port' => 18083, 'url' => 'http://localhost:18083']);
        $html = view('aeris::sites.partials.organization-table', ['organization' => $organization,
            'sites' => collect([$site->fresh()->load('environments')])])->render();
        $xpath = $this->document($html);
        $this->assertSame(1, $xpath->query('//tbody[@data-search]')->length);
        $this->assertSame(1, $xpath->query('//th[@scope="rowgroup" and @colspan="3"]')->length);
        $this->assertSame(2, $xpath->query('//tr[@class="organization-environment-row"]')->length);
        $this->assertSame(1, $xpath->query('//a[@class="organization-site-review"]')->length);
        $this->assertSame(2, $xpath->query('//a[@target="_blank"]')->length);
        $this->assertStringNotContainsString('An operation or reservation needs review.', $html);
        Http::assertNothingSent();
    }

    /**
     * Keep the heading and status together and expose profiles only while stopped.
     *
     * @return void
     */
    public function test_environment_heading_pairs_with_its_status_and_stopped_cards_have_resource_profiles(): void
    {
        $site = $this->site();
        $site->update(['resource_plan' => ResourcePlans::profiles()['standard']]);
        $environment = $site->developmentEnvironment;
        $environment->update(['resource_allocation' => ResourceAllocations::defaults('development')]);
        $xpath = $this->document($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->getContent());
        $title = $xpath->query('//*[@class="environment-title"]')->item(0);
        $this->assertSame('Development', trim($xpath->query('./h3', $title)->item(0)->textContent));
        $this->assertSame('running', trim($xpath->query('./span[contains(@class, "status")]', $title)->item(0)->textContent));
        $this->assertStringNotContainsString('|', $title->textContent);
        $this->assertSame(0, $xpath->query('//input[@type="range"]')->length);
        $environment->update(['status' => 'stopped']);
        $page = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertSee('environmentResourceAllocation', false);
        $xpath = $this->document($page->getContent());
        $script = $xpath->query('//head/script[@data-navigate-track]')->item(0);
        $this->assertNotNull($script);
        $this->assertMatchesRegularExpression('/\\?v=[a-f0-9]{64}$/', $script->getAttribute('src'));
        $this->assertSame(0, $xpath->query('//input[@type="range"]')->length);
        $this->assertSame(3, $xpath->query('//div[@class="resource-profile"]//tbody/tr/td/button')->length);
        $this->assertSame(1, $xpath->query('//input[@name="resource_app_memory_mb" and @type="number"]')->length);
        Http::assertNothingSent();
    }

    /**
     * Offer destination profile buttons in a wider migration-only dialog.
     *
     * @return void
     */
    public function test_migration_dialog_has_profile_buttons_without_sliders(): void
    {
        $site = $this->site();
        $site->update(['resource_plan' => ResourcePlans::profiles()['standard']]);
        $site->developmentEnvironment->update(['resource_allocation' => ResourceAllocations::defaults('development')]);
        $destination = WorkerConnection::create(['name' => 'Destination', 'url' => 'https://destination.example.test', 'token' => str_repeat('d', 32)]);
        $site->organization->workerAssignments()->create(['worker_connection_id' => $destination->id]);
        $page = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk();
        $xpath = $this->document($page->getContent());
        $dialog = '//dialog[contains(concat(" ", normalize-space(@class), " "), " dialog-lg ")]';
        $this->assertSame(1, $xpath->query($dialog)->length);
        $this->assertSame(3, $xpath->query($dialog.'//*[@class="resource-profile-options"]/button')->length);
        $this->assertSame(0, $xpath->query('//input[@type="range"]')->length);
        Http::assertNothingSent();
    }

    /**
     * Present all validation bags once, with escaped copy and configured support.
     *
     * @return void
     */
    public function test_request_errors_share_one_notification_region_and_support_dialog(): void
    {
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Example',
            'support_email' => 'help@example.test', 'support_url' => 'https://support.example.test']);
        config(['aeris-copy.pages.shared.notices.error-heading' => '<b>Review these details</b>']);
        $errors = (new ViewErrorBag)
            ->put('default', new MessageBag(['name' => '<script>unsafe()</script>']))
            ->put('confirmTwoFactorAuthentication', new MessageBag(['code' => 'The code is incorrect.']));

        $page = $this->withSession(['errors' => $errors])->get('/workers/create')->assertOk();
        $xpath = $this->document($page->getContent());
        $this->assertSame(1, $xpath->query('//*[@data-page-notices]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@data-notice-dialog]')->length);
        $this->assertSame(2, $xpath->query('//ul[@data-notice-details]/li')->length);
        $this->assertSame(0, $xpath->query('//ul[@data-notice-details]//script')->length);
        $this->assertSame(0, $xpath->query('//*[@id="page-error-heading"]/b')->length);
        $this->assertSame(1, $xpath->query('//dialog[@data-notice-dialog]//a[@href="mailto:help@example.test"]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@data-notice-dialog]//a[@href="https://support.example.test"]')->length);
        Http::assertNothingSent();
        $this->view('aeris::components.page-notices', ['errors' => new MessageBag(['name' => 'Single-bag message.'])])
            ->assertSee('Single-bag message.');
    }

    /**
     * Represent a restore and its safety backup as one task and progress indicator.
     *
     * @return void
     */
    public function test_site_jobs_combine_recovery_and_safety_backup_without_duplicate_progress(): void
    {
        $site = $this->site();
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'restore', 'state' => 'running', 'phase' => 'restoring', 'environments' => [], 'routing' => []]);
        $site->developmentEnvironment->update(['worker_action_pending' => 'recovery:'.$recovery->id]);
        $this->backup($site, ['site_recovery_id' => $recovery->id]);

        $page = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk();
        $xpath = $this->document($page->getContent());
        $this->assertSame(1, $xpath->query('//*[@data-site-jobs]//section')->length);
        $this->assertSame(1, $xpath->query('//*[@data-site-jobs]//li')->length);
        $this->assertSame(1, $xpath->query('//*[@role="progressbar"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-completed-activity]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-site-jobs]//button')->length);
        $this->assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " environment-card ")]//*[@role="progressbar"]')->length);
        $this->assertSame(0, $xpath->query('//table//*[@role="progressbar"]')->length);
        $page->assertSee('Restoring files and database');
    }

    /**
     * Stop uncertain progress and show a failed backup once in the issues panel.
     *
     * @return void
     */
    public function test_failed_backup_pauses_progress_and_deduplicates_visible_errors(): void
    {
        $site = $this->site();
        $site->developmentEnvironment->update(['worker_action_pending' => 'backup', 'error' => 'The backup service is unavailable.']);
        $this->backup($site, ['error' => 'The backup service is unavailable.']);
        $page = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk();
        $xpath = $this->document($page->getContent());
        $this->assertSame(1, $xpath->query('//*[@data-site-issues]//tr[contains(@class, "site-issue")][contains(., "The backup service is unavailable.")]')->length);
        $this->assertSame(0, $xpath->query('//ul[@data-notice-details]/li')->length);
        $this->assertSame(0, $xpath->query('//*[@role="progressbar"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-job-active]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-completed-activity]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-site-jobs]//button')->length);
        $this->assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " environment-card ")]//*[contains(concat(" ", normalize-space(@class), " "), " error ")]')->length);
        $page->assertSee('Needs attention');
    }

    /**
     * Keep the most recent completed task visible without implying it is still running.
     *
     * @return void
     */
    public function test_latest_completed_job_remains_visible_without_a_progress_indicator(): void
    {
        $site = $this->site();
        $this->backup($site, ['state' => 'ready', 'phase' => 'complete']);
        $page = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk();
        $xpath = $this->document($page->getContent());
        $this->assertSame(1, $xpath->query('//*[@data-site-jobs]//li')->length);
        $this->assertSame(1, $xpath->query('//*[@data-site-jobs]//time')->length);
        $this->assertSame(0, $xpath->query('//*[@role="progressbar"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-completed-activity]//button[@aria-label="Dismiss completed activity"]')->length);
        $activity = $xpath->query('//*[@data-completed-activity]')->item(0)->getAttribute('data-completed-activity');
        $page->assertSee('Backup: Development')->assertSee('Complete');
        $same = $this->document($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->getContent());
        $this->assertSame($activity, $same->query('//*[@data-completed-activity]')->item(0)->getAttribute('data-completed-activity'));
        $this->travel(1)->minutes();
        $this->backup($site, ['state' => 'ready', 'phase' => 'complete']);
        $new = $this->document($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->getContent());
        $this->assertNotSame($activity, $new->query('//*[@data-completed-activity]')->item(0)->getAttribute('data-completed-activity'));
    }

    /**
     * Parse rendered markup without treating HTML5 element warnings as test failures.
     *
     * @param  string  $html  Rendered page.
     * @return DOMXPath Searchable document.
     */
    private function document(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    /**
     * Create an isolated local site without contacting its worker.
     *
     * @return Site Ready site.
     */
    /**
     * Surface missing queue telemetry separately from site container failures.
     *
     * @return void
     */
    public function test_stalled_transfer_shows_actionable_queue_warning_that_clears_when_consumer_reports(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.queue' => 'default']);
        $site = $this->site()->load('environments');
        $backup = $this->backup($site, ['state' => 'transferring']);
        $backup->forceFill(['created_at' => now()->subMinutes(2)])->save();
        $data = ['site' => $site, 'siteBackups' => collect([$backup]),
            'siteRecoveries' => collect(), 'syncRuns' => collect()];
        $html = view('aeris::sites.partials.queue-health', $data)->render();
        $this->assertStringContainsString('Background jobs need attention', $html);
        $this->assertStringContainsString('Check whether the Aeris queue service is running', $html);
        $this->assertStringContainsString('/logs', $html);
        $this->assertStringNotContainsString('Some site containers are unavailable', $html);
        Event::dispatch(new Looping('database', 'default'));
        $this->assertStringNotContainsString('Background jobs need attention', view('aeris::sites.partials.queue-health', $data)->render());
        Http::assertNothingSent();
    }

    /**
     * Show a stale operation once, tagged with its environment, with a single check action.
     *
     * @return void
     */
    public function test_stale_operation_is_one_environment_issue_with_one_action(): void
    {
        $site = $this->site();
        $site->developmentEnvironment->update(['worker_action_pending' => 'resources', 'status' => 'stopped']);
        $fresh = $this->document($this->get('/organizations/'.$site->organization_id.'/sites/'.$site->id)->assertOk()->getContent());
        $this->assertSame(0, $fresh->query('//*[@data-site-issues]//tr[contains(@class, "site-issue")]')->length);
        $this->travel(5)->minutes();
        $response = $this->get('/organizations/'.$site->organization_id.'/sites/'.$site->id)->assertOk();
        $xpath = $this->document($response->getContent());
        $this->assertSame(1, $xpath->query('//*[@data-site-issues]//tr[contains(@class, "site-issue")]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-site-issues]//tr[contains(@class, "site-issue")]//*[contains(@class, "site-issue-scope")][text()="Development"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-site-issues]//form[contains(@action, "/recover")]//button[@aria-label="Check and fix"]')->length);
        $this->assertSame(1, $xpath->query('//*[contains(@class, "environment-card")]//a[@href="#site-issues"]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class, "environment-card")]//form[contains(@action, "/recover")]')->length);
        $response->assertSee('Development resource limits were not changed')->assertDontSee('Resolve operation');
    }

    private function site(): Site
    {
        $worker = WorkerConnection::create(['name' => 'Example worker', 'url' => 'https://worker.example.test', 'token' => str_repeat('w', 32)]);
        $organization = Organization::create(['name' => 'Site owner', 'slug' => 'site-owner']);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'title' => 'Example', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18082, 'url' => 'http://localhost:18082', 'status' => 'ready']);

        return $site->fresh();
    }

    /**
     * Queue a backup with optional recovery ownership or failure details.
     *
     * @param  Site  $site  Source site.
     * @param  array<string, mixed>  $attributes  Scenario changes.
     * @return SiteBackup Queued backup.
     */
    private function backup(Site $site, array $attributes = []): SiteBackup
    {
        $environment = $site->developmentEnvironment;

        return SiteBackup::create(array_replace(['site_id' => $site->id, 'organization_id' => $site->organization_id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $site->slug, 'environment' => $environment->name,
            'state' => 'queued', 'phase' => 'queued'], $attributes));
    }
}
