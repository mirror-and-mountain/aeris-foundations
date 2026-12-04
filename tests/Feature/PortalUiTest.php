<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\WorkerConnection;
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
     * Present all validation bags once, with escaped copy and configured support.
     *
     * @return void
     */
    public function test_request_errors_share_one_notification_region_and_support_dialog(): void
    {
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Example', 'palette' => 'forest',
            'support_email' => 'help@example.test', 'support_url' => 'https://support.example.test']);
        config(['aeris-copy.common.notices.error-heading' => '<b>Review these details</b>']);
        $errors = (new ViewErrorBag)
            ->put('default', new MessageBag(['name' => '<script>unsafe()</script>']))
            ->put('confirmTwoFactorAuthentication', new MessageBag(['code' => 'The code is incorrect.']));

        $page = $this->withSession(['errors' => $errors])->get('/management/workers/create')->assertOk();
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

        $page = $this->get("/management/sites/{$site->id}")->assertOk();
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
     * Stop uncertain progress while showing one shared error dialog to administrators.
     *
     * @return void
     */
    public function test_failed_backup_pauses_progress_and_deduplicates_visible_errors(): void
    {
        $site = $this->site();
        $site->developmentEnvironment->update(['worker_action_pending' => 'backup', 'error' => 'The backup service is unavailable.']);
        $this->backup($site, ['error' => 'The backup service is unavailable.']);
        $page = $this->get("/management/sites/{$site->id}")->assertOk();
        $xpath = $this->document($page->getContent());
        $this->assertSame(1, $xpath->query('//*[@data-page-notices]')->length);
        $this->assertSame(1, $xpath->query('//ul[@data-notice-details]/li')->length);
        $this->assertSame(0, $xpath->query('//*[@role="progressbar"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-job-active]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-completed-activity]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-site-jobs]//button')->length);
        $this->assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " environment-card ")]//*[contains(concat(" ", normalize-space(@class), " "), " error ")]')->length);
        $page->assertSee('Needs attention')->assertSee('Support contact details have not been added');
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
        $page = $this->get("/management/sites/{$site->id}")->assertOk();
        $xpath = $this->document($page->getContent());
        $this->assertSame(1, $xpath->query('//*[@data-site-jobs]//li')->length);
        $this->assertSame(1, $xpath->query('//*[@data-site-jobs]//time')->length);
        $this->assertSame(0, $xpath->query('//*[@role="progressbar"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-completed-activity]//button[@aria-label="Dismiss completed activity"]')->length);
        $activity = $xpath->query('//*[@data-completed-activity]')->item(0)->getAttribute('data-completed-activity');
        $page->assertSee('Backup: Development')->assertSee('Complete');
        $same = $this->document($this->get("/management/sites/{$site->id}")->assertOk()->getContent());
        $this->assertSame($activity, $same->query('//*[@data-completed-activity]')->item(0)->getAttribute('data-completed-activity'));
        $this->travel(1)->minutes();
        $this->backup($site, ['state' => 'ready', 'phase' => 'complete']);
        $new = $this->document($this->get("/management/sites/{$site->id}")->assertOk()->getContent());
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
    private function site(): Site
    {
        $worker = WorkerConnection::create(['name' => 'Example worker', 'url' => 'https://worker.example.test', 'token' => str_repeat('w', 32)]);
        $site = Site::create(['slug' => 'example', 'title' => 'Example']);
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

        return SiteBackup::create(array_replace(['site_id' => $site->id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $site->slug, 'environment' => $environment->name,
            'state' => 'queued', 'phase' => 'queued'], $attributes));
    }
}
