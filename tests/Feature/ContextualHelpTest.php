<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;
use InvalidArgumentException;
use MM\Aeris\AerisServiceProvider;
use MM\Aeris\Support\Copy;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class ContextualHelpTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Authenticate without contacting workers or providers.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        $this->signInManager();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
        ]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * Preserve nested defaults when a host customizes only one page element.
     *
     * @return void
     */
    public function test_partial_page_copy_overrides_preserve_other_defaults(): void
    {
        config(['aeris-page-copy' => ['integrations' => ['cloudflare' => ['text-cloudflare-account' => 'My account']]]]);
        (new AerisServiceProvider($this->app))->register();

        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee('My account')->assertSee('Domains and tunnels')->assertSee('Private R2 bucket');
    }

    /**
     * Merge each published copy file into its aeris-copy group over the package defaults.
     *
     * @return void
     */
    public function test_each_copy_file_overrides_only_its_own_group(): void
    {
        config([
            'aeris-page-copy' => ['layout' => ['text-dashboard' => 'Overview']],
            'aeris-guides-copy' => ['workers' => ['index' => ['custom' => 'Guide override']]],
            'aeris-forms-copy' => ['sites' => ['custom' => 'Form override']],
            'aeris-messages-copy' => ['shared' => ['custom' => 'Message override']],
        ]);
        (new AerisServiceProvider($this->app))->register();

        $this->assertSame('Overview', Copy::text('pages.layout.text-dashboard'));
        $this->assertSame('Workers', Copy::text('pages.layout.text-workers'));
        $this->assertSame('Guide override', Copy::text('guides.workers.index.custom'));
        $this->assertSame('Form override', Copy::text('forms.sites.custom'));
        $this->assertSame('Message override', Copy::text('messages.shared.custom'));
        $this->assertSame(['pages', 'guides', 'forms', 'messages'], array_keys(config('aeris-copy')));
    }

    /**
     * Reject a malformed host copy file instead of silently losing its overrides.
     *
     * @return void
     */
    public function test_copy_files_must_return_arrays(): void
    {
        config(['aeris-page-copy' => 'Invalid page configuration']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Aeris copy configuration must be a hierarchical array: aeris-page-copy');

        (new AerisServiceProvider($this->app))->register();
    }

    /**
     * Share customizable settings navigation across its pages and retain defaults.
     *
     * @return void
     */
    public function test_settings_navigation_uses_current_copy_overrides(): void
    {
        config(['aeris-page-copy' => ['settings' => ['navigation' => [
            'title' => 'Customized settings',
            'general' => 'Customized general',
        ]]]]);
        (new AerisServiceProvider($this->app))->register();

        foreach (['/settings', '/settings/backups', '/settings/integrations', '/settings/features', '/settings/api'] as $url) {
            $this->get($url)->assertOk()->assertSee('Customized settings')
                ->assertSee('Customized general')->assertSee('Backups');
        }
    }

    /**
     * Resolve themed guide copy and preserve sibling defaults after an override.
     *
     * @return void
     */
    public function test_themed_guide_overrides_are_rendered(): void
    {
        config(['aeris-copy.guides.cloudflare.integration.account.p-enter-your-account-credentials-test-access-to' => 'Customized account guidance.']);

        $this->get('/integrations/cloudflare')->assertOk()->assertSee('Customized account guidance.')
            ->assertSee('Paste the API token');
    }

    /**
     * Escape configurable text and replacement values even when they contain markup.
     *
     * @return void
     */
    public function test_copy_and_guide_titles_are_escaped(): void
    {
        $unsafe = '<img src=x onerror=alert(1)>';
        config(['aeris-copy.pages.integrations.cloudflare.text-cloudflare-account' => $unsafe]);
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee(e($unsafe), false)->assertDontSee($unsafe, false);

        config(['aeris-copy.pages.shared.help.open' => 'Learn about :topic']);
        $markup = Blade::render("@copy('pages.shared.help.open', ['topic' => \$topic])", ['topic' => $unsafe]);
        $this->assertSame('Learn about '.e($unsafe), $markup);
    }

    /**
     * Make extension-field labels and descriptions editable without inline help.
     *
     * @return void
     */
    public function test_extension_field_help_uses_the_shared_guide(): void
    {
        config([
            'aeris.forms.organization' => ['reference' => [
                'label' => 'Original reference', 'help' => 'Original description', 'rules' => ['nullable', 'string'],
            ]],
            'aeris-copy.forms.organization.create.reference' => [
                'label' => 'Customer reference', 'description' => 'Use your billing reference.',
            ],
        ]);
        $markup = view('aeris::forms.fields', ['form' => 'organization', 'operation' => 'create', 'record' => null,
            'errors' => new ViewErrorBag])->render();
        $this->assertStringContainsString('Customer reference', $markup);
        $this->assertMatchesRegularExpression('/<template[^>]*>\\s*<p>Use your billing reference\\.<\\/p>\\s*<\\/template>/', $markup);
        $this->assertStringNotContainsString('Original description', $markup);
        $this->assertStringNotContainsString('<small>', $markup);
    }

    /**
     * Keep service instructions accessible before connection without inline prose.
     *
     * @return void
     */
    public function test_disconnected_service_help_is_inside_its_heading_and_inert(): void
    {
        $markup = $this->get('/integrations/cloudflare')->assertOk()->getContent();
        $document = new \DOMDocument;
        $this->assertTrue($document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);
        $this->assertSame(3, $xpath->query('//fieldset[@disabled]/legend//button[@data-aeris-guide]')->length);
        foreach (['domains', 'storage', 'email'] as $service) {
            $this->assertSame(1, $xpath->query('//form[input[@name="service" and @value="'.$service.'"]]/fieldset[@disabled]/legend//button[@data-aeris-guide]')->length);
        }
        $this->assertSame(0, $xpath->query('//button[@data-aeris-guide][not(@type="button")]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@id="aeris-guide-drawer"]')->length);
        $help = Copy::text('guides.cloudflare.integration.account.p-enter-your-account-credentials-test-access-to');
        $this->assertStringContainsString($help, $xpath->query('//template')->item(1)->textContent);
        $this->assertSame(0, $xpath->query('//p[not(ancestor::template)][contains(text(), "Enter your account credentials")]')->length);
    }

    /**
     * Report a broken copy key rather than silently rendering a missing label.
     *
     * @return void
     */
    public function test_missing_copy_is_an_explicit_configuration_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Aeris copy must be a string: missing.page.heading');
        Copy::text('missing.page.heading');
    }
}
