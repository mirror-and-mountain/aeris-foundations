<?php

namespace Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use MM\Aeris\Features\Card;
use MM\Aeris\Features\Feature;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\FeatureSettings;
use MM\Aeris\Features\Form;
use MM\Aeris\Features\Guide;
use MM\Aeris\Features\Integration;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Features\Page;
use MM\Aeris\Features\Scope;
use MM\Aeris\Features\Setting;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Integrations\Models\Integration as IntegrationRecord;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use RuntimeException;
use Tests\TestCase;

class FeatureApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Load a real package-style service provider alongside Aeris.
     *
     * @param  Application  $app  Test host.
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FixtureFeatureProvider::class];
    }

    /**
     * Authenticate an operator without external service calls.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->requireManagementMfa(false);
        $this->actingAs(User::create(['name' => 'Operator', 'email' => 'operator@example.test',
            'password' => 'example-password', 'role' => 'super_admin']), 'web')
            ->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * Render package pages, navigation, cards and styled forms through native boundaries.
     *
     * @return void
     */
    public function test_package_pages_forms_cards_and_integrations_render(): void
    {
        $this->get('/extensions/tests.example/overview')->assertOk()->assertSee('Extension content')
            ->assertSee('Page reference')->assertSee('name="note"', false)->assertSee('Send feedback')
            ->assertSee('Example contextual guidance.')->assertSee('data-guide-title="Example help"', false)
            ->assertSee('aeris-guide-drawer');
        $this->get('/settings')->assertOk()->assertSee('Example settings')->assertSee('/extensions/tests.example/overview', false);
        $this->get('/')->assertOk()->assertSee('Card reference');
        IntegrationRecord::create(['provider' => 'example', 'settings' => ['connected' => true]]);
        $this->get('/settings/integrations')->assertOk()->assertSee('Connected example')->assertSee('Cloudflare');
        $this->assertSame(['note' => 'Useful feedback'],
            app(FormFields::class)->validate('tests.feedback', 'create', Request::create('/feedback', 'POST', ['note' => 'Useful feedback', 'role' => 'super_admin'])));
    }

    /**
     * Hide disabled contributions while retaining configuration pages.
     *
     * @return void
     */
    public function test_disabled_features_do_not_render_pages_cards_or_integrations(): void
    {
        config(['tests.feature_enabled' => false]);
        $this->get('/extensions/tests.example/overview')->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('Card reference');
        $this->get('/settings/integrations')->assertOk()->assertDontSee('Example integration');
        $this->get('/settings/extensions/tests.example')->assertOk()->assertSee('Enable checkout');
        $this->assertStringNotContainsString('data-aeris-guide', Blade::render('<x-aeris::guide name="tests.example.overview" />'));
    }

    /**
     * Keep operator settings and pages inaccessible to organization managers.
     *
     * @return void
     */
    public function test_operator_extensions_cannot_be_accessed_by_assigned_managers(): void
    {
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'example-password', 'role' => 'organization_manager']);
        $this->actingAs($manager, 'web');
        $this->get('/extensions/tests.example/overview')->assertForbidden();
        $this->get('/settings/extensions/tests.example')->assertForbidden();
        $this->put('/settings/extensions/tests.example', ['feature_settings' => ['checkout' => true]])->assertForbidden();
        $this->assertDatabaseCount('feature_configurations', 0);
    }

    /**
     * Resolve organization data only for explicitly assigned organizations.
     *
     * @return void
     */
    public function test_organization_extensions_require_assignment_and_reject_operator_fields(): void
    {
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'example-password', 'role' => 'organization_manager']);
        $allowed = Organization::create(['name' => 'Allowed organization', 'slug' => 'allowed']);
        $other = Organization::create(['name' => 'Other organization', 'slug' => 'other']);
        $manager->organizationAssignments()->create(['organization_id' => $allowed->id]);
        $this->actingAs($manager, 'web');
        $this->get("/organizations/{$allowed->id}/extensions/tests.example/pages/organization")->assertOk()->assertSee('Allowed organization');
        $this->get("/organizations/{$other->id}/extensions/tests.example/pages/organization")->assertNotFound();
        $this->put("/organizations/{$allowed->id}/extensions/tests.example/settings", ['feature_settings' => ['checkout' => true]])->assertSessionHasErrors('feature_settings');
        $this->put("/organizations/{$allowed->id}/extensions/tests.example/settings", ['feature_settings' => ['reference' => 'Organization reference']])->assertRedirect();
        $this->assertSame(['reference' => 'Organization reference'],
            app(FeatureSettings::class)->values(app(Features::class)->get('tests.example'), $allowed));
        $this->assertSame(['reference' => null],
            app(FeatureSettings::class)->values(app(Features::class)->get('tests.example'), $other));
    }

    /**
     * Store secrets encrypted and never redisplay or flash their values.
     *
     * @return void
     */
    public function test_settings_are_validated_encrypted_and_masked(): void
    {
        $this->put('/settings/extensions/tests.example', ['feature_settings' => ['checkout' => '1', 'token' => 'fixture-secret']])->assertRedirect();
        $record = FeatureConfiguration::firstOrFail();
        $this->assertStringNotContainsString('fixture-secret', $record->getRawOriginal('settings'));
        $this->assertArrayNotHasKey('settings', $record->toArray());
        $this->get('/settings/extensions/tests.example')->assertOk()->assertDontSee('fixture-secret');
        $this->put('/settings/extensions/tests.example', ['feature_settings' => ['checkout' => '0', 'token' => '']])->assertRedirect();
        $values = app(FeatureSettings::class)->values(app(Features::class)->get('tests.example'));
        $this->assertSame(['checkout' => false, 'token' => 'fixture-secret'], $values);
        $response = $this->put('/settings/extensions/tests.example', ['feature_settings' => ['checkout' => 'invalid', 'token' => 'other-secret']]);
        $response->assertSessionHasErrors('feature_settings.checkout');
        $this->assertStringNotContainsString('other-secret', json_encode(session()->getOldInput()));
    }

    /**
     * Require an initial secret while allowing an existing secret to stay masked.
     *
     * @return void
     */
    public function test_required_secrets_cannot_be_skipped_before_initial_configuration(): void
    {
        app(Features::class)->register(new Feature('tests.required', 'Required connection', settings: [
            new Setting('token', 'Required token', ['required', 'string'], secret: true),
        ]));
        $this->put('/settings/extensions/tests.required', ['feature_settings' => ['token' => '']])->assertSessionHasErrors('feature_settings.token');
        $this->assertDatabaseCount('feature_configurations', 0);
        $this->put('/settings/extensions/tests.required', ['feature_settings' => ['token' => 'fixture-secret']])->assertRedirect();
        $this->put('/settings/extensions/tests.required', ['feature_settings' => ['token' => '']])->assertRedirect();
    }

    /**
     * Apply priorities stably, skip disabled owners and remove exact callbacks.
     *
     * @return void
     */
    public function test_filters_are_ordered_removable_and_feature_aware(): void
    {
        $features = app(Features::class);
        $removed = fn (string $value): string => $value.'removed';
        $features->addFilter('tests.pipeline', fn (string $value, string $suffix): string => $value.$suffix, 20);
        $features->addFilter('tests.pipeline', fn (string $value): string => $value.'first-', 10);
        $features->addFilter('tests.pipeline', fn (string $value): string => $value.'second-', 10);
        $features->addFilter('tests.pipeline', $removed, 10);
        $features->removeFilter('tests.pipeline', $removed);
        $features->addFilter('tests.pipeline', fn (string $value): string => $value.'disabled-', 5, 'tests.example');
        config(['tests.feature_enabled' => false]);
        $this->assertSame('first-second-last', $features->applyFilters('tests.pipeline', '', 'last'));
    }

    /**
     * Let packages filter native fields without replacing protected core fields.
     *
     * @return void
     */
    public function test_native_form_filters_are_validated_and_cannot_override_core_fields(): void
    {
        $worker = WorkerConnection::create(['name' => 'Fixture worker', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('a', 32)]);
        $organization = Organization::create(['name' => 'Example organization', 'slug' => 'example-org']);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->fakeCloudflareSiteRouting();
        $features = app(Features::class);
        $features->addFilter('forms.site', fn (Form $form): Form => new Form($form->id, 'Configure customer site', $form->fields));
        $features->addFilter('forms.site.fields', fn (array $fields): array => $fields + [
            'reference' => ['label' => 'Customer reference', 'rules' => ['required', 'string', 'max:40']],
        ]);
        $this->get("/organizations/{$organization->id}/sites/create")->assertOk()->assertSee('Configure customer site')->assertSee('Customer reference');
        $this->assertSame(['reference' => 'Valid reference'], app(FormFields::class)->validateInput('site', 'create',
            ['reference' => 'Valid reference', 'title' => 'Native title'], request()));
        $features->addFilter('forms.site.fields', fn (array $fields): array => $fields + [
            'worker_connection_id' => ['label' => 'Unsafe worker override', 'rules' => ['nullable']],
        ]);
        $this->expectException(InvalidArgumentException::class);
        app(FormFields::class)->fields('site', 'create', request());
    }

    /**
     * Refuse invalid form-filter output rather than silently using native defaults.
     *
     * @return void
     */
    public function test_form_filters_must_keep_their_declared_type_and_identifier(): void
    {
        app(Features::class)->addFilter('forms.site', fn (): Form => new Form('different', 'Wrong identifier'));
        $this->expectException(InvalidArgumentException::class);
        app(FormFields::class)->fields('site', 'create', request());
    }

    /**
     * Reject duplicate definitions and dependency cycles explicitly.
     *
     * @return void
     */
    public function test_registration_rejects_duplicates_and_dependency_cycles(): void
    {
        $features = app(Features::class);
        $features->register(new Feature('tests.first', 'First', dependencies: ['tests.second']));
        $features->register(new Feature('tests.second', 'Second', dependencies: ['tests.first']));
        try {
            $features->enabled('tests.first');
            $this->fail('Cyclic dependencies must fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Cyclic Aeris feature dependency', $exception->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $features->register(new Feature('tests.example', 'Duplicate'));
    }

    /**
     * Do not execute view-data factories for denied contributions.
     *
     * @return void
     */
    public function test_visibility_is_checked_before_resolving_page_or_card_data(): void
    {
        app(Features::class)->register(new Feature('tests.hidden', 'Hidden', pages: [
            new Page('hidden', 'Hidden page', 'fixtures::feature-page', visible: fn (): bool => false,
                data: fn () => throw new RuntimeException('Unauthorized data factory ran')),
        ], cards: [
            new Card('hidden', 'fixtures::feature-page', visible: fn (): bool => false,
                data: fn () => throw new RuntimeException('Unauthorized card factory ran')),
        ]));
        $this->get('/extensions/tests.hidden/hidden')->assertForbidden();
        $this->get('/')->assertOk()->assertDontSee('Hidden page');
    }

    /**
     * Merge published package copy without removing native or sibling defaults.
     *
     * @return void
     */
    public function test_package_copy_overrides_are_namespaced_and_preserve_nested_defaults(): void
    {
        config(['example-page-copy' => ['overview' => ['title' => 'Custom example']]]);
        Copy::registerNamespace('tests-example', ['pages' => __DIR__.'/../Fixtures/copy/example-page-copy.php']);
        $this->assertSame('Custom example', Copy::text('extensions.tests-example.pages.overview.title'));
        $this->assertSame('Example description for Site A.', Copy::text('extensions.tests-example.pages.overview.description', ['site' => 'Site A']));
        $this->assertSame('Example help', Copy::text('extensions.tests-example.guides.overview.title'));
        $this->assertSame('Settings', Copy::text('pages.layout.text-settings'));
    }

    /**
     * Reject malformed published overrides rather than silently discarding them.
     *
     * @return void
     */
    public function test_invalid_package_copy_overrides_are_reported(): void
    {
        config(['example-page-copy' => 'invalid']);
        $this->expectException(InvalidArgumentException::class);
        Copy::registerNamespace('tests-example', ['pages' => __DIR__.'/../Fixtures/copy/example-page-copy.php']);
    }
}

class FixtureFeatureProvider extends ServiceProvider
{
    /**
     * Register optional publishable configuration without depending on native provider order.
     *
     * @return void
     */
    public function register(): void
    {
        $files = [
            'pages' => __DIR__.'/../Fixtures/copy/example-page-copy.php',
            'guides' => __DIR__.'/../Fixtures/copy/example-guide-copy.php',
        ];
        Copy::registerNamespace('tests-example', $files);
        $this->publishes([
            $files['pages'] => config_path('example-page-copy.php'),
            $files['guides'] => config_path('example-guide-copy.php'),
        ], 'tests-example-copy');
    }

    /**
     * Register package-owned UI and configuration using the public API.
     *
     * @param  Features  $features  Aeris registry.
     * @return void
     */
    public function boot(Features $features): void
    {
        $this->loadViewsFrom(__DIR__.'/../Fixtures/views', 'fixtures');
        $features->register(new Feature('tests.example', 'Example settings', pages: [
            new Page('overview', Copy::text('extensions.tests-example.pages.overview.title'), 'fixtures::feature-page', section: 'workspace',
                data: fn (): array => ['reference' => 'Page reference']),
            new Page('organization', 'Example organization', 'fixtures::feature-page', Scope::Organization, 'organization',
                data: fn (Request $request, Organization $organization): array => ['reference' => $organization->name]),
        ], cards: [
            new Card('example', 'fixtures::feature-page', data: fn (): array => ['reference' => 'Card reference']),
        ], forms: [
            new Form('tests.feedback', 'Feedback', ['note' => ['label' => 'Feedback', 'type' => 'textarea', 'rules' => ['required', 'string', 'max:40']]]),
        ], settings: [
            new Setting('checkout', 'Enable checkout', ['required', 'boolean'], false, 'checkbox'),
            new Setting('token', 'Provider token', ['nullable', 'string', 'max:200'], secret: true),
            new Setting('reference', 'Organization reference', ['required', 'string', 'max:40'], scope: Scope::Organization),
        ], integrations: [
            new Integration('example', 'Example integration', 'fixtures::feature-integration',
                fn (IntegrationRecord $record): bool => ($record->settings['connected'] ?? false) === true),
        ], enabled: fn (): bool => config('tests.feature_enabled', true), guides: [
            new Guide('tests.example.overview', Copy::text('extensions.tests-example.guides.overview.title'), 'fixtures::feature-guide'),
        ]));
    }
}
