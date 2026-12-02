<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Livewire\Livewire;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Livewire\OrganizationManager;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\User;
use MM\Aeris\Services\CreateUserAccount;
use Tests\TestCase;

class FormExtensionsTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('aeris.models', [
            'portal_user' => ExtendedPortalUser::class,
            'user' => ExtendedUser::class,
            'organization' => ExtendedOrganization::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['portal_users', 'users', 'organizations'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->string('reference')->nullable());
        }
        config([
            'aeris.management_require_mfa' => false,
            'aeris.organizations_enabled' => true,
            'aeris.users_enabled' => true,
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'aeris.forms.portal_user.reference' => ['label' => 'Staff reference', 'rules' => ['required', 'string', 'max:20']],
            'aeris.forms.user.reference' => ['label' => 'User reference', 'rules' => ['required', 'string', 'max:20']],
            'aeris.forms.organization.reference' => ['label' => 'Billing reference', 'rules' => ['required', 'string', 'max:20']],
        ]);
    }

    public function test_portal_user_extensions_render_validate_and_save_on_create_and_edit(): void
    {
        $operator = ExtendedPortalUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password']);
        $this->actingAs($operator, 'management')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/management/portal-users/create')->assertOk()->assertSee('Staff reference');
        $data = ['name' => 'Other', 'email' => 'other@example.test', 'password' => 'example-password', 'password_confirmation' => 'example-password', 'role' => 'view_only'];
        $this->post('/management/portal-users', $data)->assertSessionHasErrors('reference');
        $this->assertDatabaseCount('portal_users', 1);
        $this->post('/management/portal-users', $data + ['reference' => 'staff-7'])->assertRedirect();
        $target = ExtendedPortalUser::where('email', $data['email'])->firstOrFail();
        $this->get('/management/portal-users/'.$target->id.'/edit')->assertOk()->assertSee('Staff reference');
        $this->put('/management/portal-users/'.$target->id, ['role' => 'view_only', 'reference' => 'staff-8', 'is_admin' => true])->assertRedirect();
        $this->assertSame('staff-8', $target->fresh()->reference);
    }

    public function test_user_extensions_save_on_creation_and_password_confirmed_profile_edit(): void
    {
        $this->post('/register', ['name' => 'User', 'email' => 'user@example.test', 'password' => 'example-password', 'password_confirmation' => 'example-password', 'reference' => 'user-7', 'email_verified_at' => now()])->assertRedirect();
        $user = ExtendedUser::firstOrFail();
        $this->assertSame('user-7', $user->reference);
        $this->assertNull($user->email_verified_at);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get('/user/security')->assertOk()->assertSee('User reference');
        $this->put('/user/security/profile', ['name' => 'Changed', 'email' => $user->email, 'reference' => 'user-8'])->assertRedirect();
        $this->assertSame('user-8', $user->fresh()->reference);
    }

    public function test_livewire_organization_creation_and_bound_edit_use_configured_models_and_fields(): void
    {
        $operator = ExtendedPortalUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password']);
        $this->actingAs($operator, 'management')->withSession(['auth.password_confirmed_at' => time()]);
        Livewire::test(OrganizationManager::class)->set('name', 'Example')->set('slug', 'example')
            ->call('create')->assertHasErrors('reference')
            ->set('extensionFields.reference', 'billing-7')->call('create')->assertHasNoErrors();
        $organization = ExtendedOrganization::firstOrFail();
        $user = ExtendedUser::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $this->assertInstanceOf(ExtendedUser::class, $organization->users()->first());
        $this->assertInstanceOf(ExtendedOrganization::class, $user->organizations()->first());
        $this->get('/management/organizations/'.$organization->id.'/settings')->assertOk()->assertSee('Billing reference')->assertSee('billing-7');
        $this->put('/management/organizations/'.$organization->id.'/details', ['name' => 'Edited', 'slug' => 'example', 'reference' => 'billing-8'])->assertRedirect();
        $this->assertSame('billing-8', $organization->fresh()->reference);
    }

    public function test_dedicated_organization_creation_page_preserves_extension_fields(): void
    {
        $operator = ExtendedPortalUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'example-password']);
        $this->actingAs($operator, 'management')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/management/organizations/create')->assertOk()->assertSee('Billing reference');
        Livewire::test(OrganizationManager::class, ['creationOnly' => true])
            ->set('name', 'Example')->set('slug', 'example')->set('extensionFields.reference', 'billing-9')
            ->call('create')->assertHasNoErrors()->assertRedirect(route('organizations.show', ExtendedOrganization::firstOrFail()));
        $this->assertSame('billing-9', ExtendedOrganization::firstOrFail()->reference);
    }

    public function test_unconfigured_and_realm_restricted_attributes_are_not_written(): void
    {
        config(['aeris.forms.user.reference.realms' => ['portal']]);
        $user = app(CreateUserAccount::class)->create(Request::create('/user/register', 'POST', [
            'name' => 'User', 'email' => 'user@example.test', 'password' => 'example-password',
            'password_confirmation' => 'example-password', 'reference' => 'forged', 'email_verified_at' => now(),
        ]));
        $this->assertNull($user->reference);
        $this->assertNull($user->email_verified_at);
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_security_sensitive_core_fields_cannot_be_registered_as_extensions(): void
    {
        config(['aeris.forms.user.email_verified_at' => ['label' => 'Verified', 'rules' => ['date']]]);
        $this->expectException(InvalidArgumentException::class);
        app(FormFields::class)->fields('user', 'create', Request::create('/user/register'));
    }
}

class ExtendedPortalUser extends PortalUser {}

class ExtendedUser extends User {}

class ExtendedOrganization extends Organization {}
