<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Livewire\Livewire;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Organizations\Livewire\OrganizationManager;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Users\Models\User;
use Tests\TestCase;

class FormExtensionsTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('aeris.models', [
            'user' => ExtendedUser::class,
            'organization' => ExtendedOrganization::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'organizations'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->string('reference')->nullable());
        }
        config([
            'aeris.management_require_mfa' => false,
            'aeris.organizations_enabled' => true,
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'aeris.forms.user.reference' => ['label' => 'Staff reference', 'rules' => ['required', 'string', 'max:20']],
            'aeris.forms.organization.reference' => ['label' => 'Billing reference', 'rules' => ['required', 'string', 'max:20']],
        ]);
    }

    public function test_portal_user_extensions_render_validate_and_save_on_create_and_edit(): void
    {
        $operator = ExtendedUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/users/create')->assertOk()->assertSee('Staff reference');
        $data = ['name' => 'Other', 'email' => 'other@example.test', 'password' => 'example-password', 'password_confirmation' => 'example-password', 'role' => 'view_only'];
        $this->post('/users', $data)->assertSessionHasErrors('reference');
        $this->assertDatabaseCount('users', 1);
        $this->post('/users', $data + ['reference' => 'staff-7'])->assertRedirect();
        $target = ExtendedUser::where('email', $data['email'])->firstOrFail();
        $this->get('/users/'.$target->id.'/edit')->assertOk()->assertSee('Staff reference');
        $this->put('/users/'.$target->id, ['role' => 'view_only', 'reference' => 'staff-8', 'is_admin' => true])->assertRedirect();
        $this->assertSame('staff-8', $target->fresh()->reference);
    }

    public function test_livewire_organization_creation_and_bound_edit_use_configured_models_and_fields(): void
    {
        $operator = ExtendedUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        Livewire::test(OrganizationManager::class)->set('name', 'Example')->set('slug', 'example')
            ->call('create')->assertHasErrors('reference')
            ->set('extensionFields.reference', 'billing-7')->call('create')->assertHasNoErrors();
        $organization = ExtendedOrganization::firstOrFail();
        $this->get('/organizations/'.$organization->id.'/settings')->assertOk()->assertSee('Billing reference')->assertSee('billing-7');
        $this->put('/organizations/'.$organization->id.'/details', ['name' => 'Edited', 'slug' => 'example', 'reference' => 'billing-8'])->assertRedirect();
        $this->assertSame('billing-8', $organization->fresh()->reference);
    }

    public function test_dedicated_organization_creation_page_preserves_extension_fields(): void
    {
        $operator = ExtendedUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/organizations/create')->assertOk()->assertSee('Billing reference');
        Livewire::test(OrganizationManager::class, ['creationOnly' => true])
            ->set('name', 'Example')->set('slug', 'example')->set('extensionFields.reference', 'billing-9')
            ->call('create')->assertHasNoErrors()->assertRedirect(route('organizations.show', ExtendedOrganization::firstOrFail()));
        $this->assertSame('billing-9', ExtendedOrganization::firstOrFail()->reference);
    }

    public function test_security_sensitive_core_fields_cannot_be_registered_as_extensions(): void
    {
        config(['aeris.forms.user.email_verified_at' => ['label' => 'Verified', 'rules' => ['date']]]);
        $this->expectException(InvalidArgumentException::class);
        app(FormFields::class)->fields('user', 'create', Request::create('/user/register'));
    }
}

class ExtendedUser extends User {}

class ExtendedOrganization extends Organization {}
