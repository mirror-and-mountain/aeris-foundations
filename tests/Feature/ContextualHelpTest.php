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
        config(['aeris-copy' => ['integrations' => ['cloudflare' => ['text-cloudflare-account' => 'My account']]]]);
        (new AerisServiceProvider($this->app))->register();

        $this->get('/management/integrations/cloudflare')->assertOk()
            ->assertSee('My account')->assertSee('Domains and tunnels')->assertSee('Private R2 bucket');
    }

    /**
     * Escape configurable text and replacement values even when they contain markup.
     *
     * @return void
     */
    public function test_copy_and_guide_titles_are_escaped(): void
    {
        $unsafe = '<img src=x onerror=alert(1)>';
        config(['aeris-copy.integrations.cloudflare.text-cloudflare-account' => $unsafe]);
        $this->get('/management/integrations/cloudflare')->assertOk()
            ->assertSee(e($unsafe), false)->assertDontSee($unsafe, false);

        config(['aeris-copy.common.help.open' => 'Learn about :topic']);
        $markup = Blade::render("@copy('common.help.open', ['topic' => \$topic])", ['topic' => $unsafe]);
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
        $markup = $this->get('/management/integrations/cloudflare')->assertOk()->getContent();
        $document = new \DOMDocument;
        $this->assertTrue($document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);
        $this->assertSame(2, $xpath->query('//fieldset[@disabled]/legend//button[@data-aeris-guide]')->length);
        $this->assertSame(0, $xpath->query('//button[@data-aeris-guide][not(@type="button")]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@id="aeris-guide-drawer"]')->length);
        $help = Copy::text('integrations.cloudflare.guides.account.p-enter-your-account-credentials-test-access-to');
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
