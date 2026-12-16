<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ViewErrorBag;
use InvalidArgumentException;
use MM\Aeris\AerisServiceProvider;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\GuideMarkdown;
use RuntimeException;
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
            'aeris-forms-copy' => ['sites' => ['custom' => 'Form override']],
            'aeris-messages-copy' => ['shared' => ['custom' => 'Message override']],
        ]);
        (new AerisServiceProvider($this->app))->register();

        $this->assertSame('Overview', Copy::text('pages.layout.text-dashboard'));
        $this->assertSame('Workers', Copy::text('pages.layout.text-workers'));
        $this->assertSame('Form override', Copy::text('forms.sites.custom'));
        $this->assertSame('Message override', Copy::text('messages.shared.custom'));
        $this->assertSame(['pages', 'forms', 'messages'], array_keys(config('aeris-copy')));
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
     * Render a published Markdown override without changing other guide defaults.
     *
     * @return void
     */
    public function test_themed_guide_overrides_are_rendered(): void
    {
        $this->withGuideOverride('integrations/cloudflare/account.md', "# Customized account guidance\n\n- **Connect** your account.\n- `Test` access.", function (): void {
            $this->get('/integrations/cloudflare')->assertOk()->assertSee('<h1>Customized account guidance</h1>', false)
                ->assertSee('<strong>Connect</strong>', false)->assertSee('<code>Test</code>', false)
                ->assertSee('Give sites public vanity addresses')
                ->assertDontSee('Paste the API token');
        });
    }

    /**
     * Keep raw HTML, unsafe links and dynamic Markdown out of rendered guides.
     *
     * @return void
     */
    public function test_markdown_guides_escape_dynamic_text_and_disable_unsafe_markup(): void
    {
        $markdown = "{{ field_help }}\n\n<img src=x onerror=alert(1)>\n\n[Unsafe](javascript:alert(1))\n\n[Safe](https://example.com)";
        $this->withGuideOverride('forms/field.md', $markdown, function (): void {
            $html = view('aeris::guides.forms.field', ['fieldHelp' => '<script>alert(1)</script> [Injected](https://evil.test)'."\n\n# Heading"])->render();
            $this->assertStringContainsString('&lt;script&gt;', $html);
            $this->assertStringContainsString('[Injected](https://evil.test)', $html);
            $this->assertStringContainsString('<a href="https://example.com">Safe</a>', $html);
            $this->assertStringNotContainsString('<script>', $html);
            $this->assertStringNotContainsString('<img', $html);
            $this->assertStringNotContainsString('href="javascript:', $html);
            $this->assertStringNotContainsString('href="https://evil.test"', $html);
            $this->assertStringNotContainsString('<h1>', $html);
            foreach (['- **List**', '+ List', '1. List', '---', '~~Strike~~', 'https://evil.test'] as $fieldHelp) {
                $html = view('aeris::guides.forms.field', compact('fieldHelp'))->render();
                foreach (['<ul>', '<ol>', '<hr', '<del>', 'href="https://evil.test"'] as $markup) {
                    $this->assertStringNotContainsString($markup, $html);
                }
            }
        });
    }

    /**
     * Preserve conditional domain guidance and dynamic site names and timeouts.
     *
     * @return void
     */
    public function test_markdown_guides_preserve_dynamic_context(): void
    {
        foreach ([true, false] as $automaticDomains) {
            $html = view('aeris::guides.organizations.domains.overview', compact('automaticDomains'))->render();
            $this->assertSame($automaticDomains, str_contains($html, '<code>www.example.com</code>'));
            $this->assertSame(! $automaticDomains, str_contains($html, 'Adding custom domains requires'));
            $this->assertStringNotContainsString('<!-- if:', $html);
        }
        $html = view('aeris::guides.environments.create.creation', [
            'site' => (object) ['title' => 'Example & Co'],
            'root' => (object) ['name' => 'development'],
        ])->render();
        $this->assertStringContainsString('Add a separate environment for Example &amp; Co.', $html);
        $this->assertStringContainsString('The theme is copied from development', $html);
        $html = view('aeris::guides.applications.meros.theme-editor.automatic-closing', [
            'editor' => ['idle_timeout_seconds' => 125],
        ])->render();
        $this->assertStringContainsString('close after 3 minutes', $html);
        $html = view('aeris::guides.settings.edit.branding')->render();
        $this->assertStringContainsString('href="'.route('management.setup').'"', $html);
    }

    /**
     * Reject an override that requires an unsupplied dynamic value.
     *
     * @return void
     */
    public function test_missing_markdown_placeholder_is_an_explicit_error(): void
    {
        $this->withGuideOverride('forms/field.md', '{{ missing_value }}', function (): void {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Missing Aeris guide placeholder: forms.field.missing_value');
            app(GuideMarkdown::class)->render('forms.field');
        });
    }

    /**
     * Reject a condition whose visibility was not supplied by its adapter.
     *
     * @return void
     */
    public function test_missing_markdown_condition_is_an_explicit_error(): void
    {
        $this->withGuideOverride('forms/field.md', '<!-- if:missing -->Content<!-- endif -->', function (): void {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Missing Aeris guide condition: forms.field.missing');
            app(GuideMarkdown::class)->render('forms.field');
        });
    }

    /**
     * Report malformed optional sections instead of showing conditional content.
     *
     * @return void
     */
    public function test_unclosed_markdown_condition_is_an_explicit_error(): void
    {
        $this->withGuideOverride('forms/field.md', '<!-- if:available -->Content', function (): void {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Malformed Aeris guide condition: forms.field');
            app(GuideMarkdown::class)->render('forms.field', [], ['available' => true]);
        });
    }

    /**
     * Prevent guide identifiers from escaping the native guide directory.
     *
     * @return void
     */
    public function test_markdown_guide_identifiers_cannot_traverse_directories(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(GuideMarkdown::class)->render('../config/aeris');
    }

    /**
     * Report missing guide content rather than rendering an empty drawer.
     *
     * @return void
     */
    public function test_missing_markdown_guide_is_an_explicit_error(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Aeris Markdown guide is missing or unreadable: missing.guide');
        app(GuideMarkdown::class)->render('missing.guide');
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
        $this->assertSame(1, $xpath->query('//fieldset[@disabled]/legend//button[@data-aeris-guide]')->length);
        $this->assertSame(1, $xpath->query('//form[input[@name="service" and @value="domains"]]/fieldset[@disabled]/legend//button[@data-aeris-guide]')->length);
        $this->assertSame(0, $xpath->query('//button[@data-aeris-guide][not(@type="button")]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@id="aeris-guide-drawer"]')->length);
        $help = 'Enter your account credentials, test access to both services, then connect.';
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

    /**
     * Run an assertion with an isolated application-level Markdown override.
     *
     * @param  string  $guide  Relative Markdown path.
     * @param  string  $markdown  Replacement guide content.
     * @param  callable(): void  $assert  Assertions executed with the override.
     * @return void
     */
    protected function withGuideOverride(string $guide, string $markdown, callable $assert): void
    {
        $path = resource_path('guides/vendor/aeris/'.$guide);
        $original = File::exists($path) ? File::get($path) : null;
        $directories = [];
        for ($directory = dirname($path); ! is_dir($directory); $directory = dirname($directory)) {
            $directories[] = $directory;
        }
        File::ensureDirectoryExists(dirname($path));
        try {
            File::put($path, $markdown);
            $assert();
        } finally {
            if ($original === null) {
                File::delete($path);
            } else {
                File::put($path, $original);
            }
            foreach ($directories as $directory) {
                if (scandir($directory) === ['.', '..']) {
                    rmdir($directory);
                }
            }
        }
    }
}
