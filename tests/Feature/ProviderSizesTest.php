<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\ProviderSize;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class ProviderSizesTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Authenticate an operator without using the development database.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        DB::table('instance_currency')->where('id', 1)->update(['currency' => 'GBP']);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * Persist and edit draft sizes without treating them as live placement policy.
     *
     * @return void
     */
    public function test_operator_can_manage_provider_size_drafts(): void
    {
        $this->get(route('infrastructure.provider-sizes'))->assertOk()
            ->assertSee('Pool members must enforce')->assertSee('Provider machine sizes');
        $size = ['provider' => 'Katapult', 'name' => 'Rock 8', 'package_id' => 'rock-8',
            'memory_gb' => 8, 'cpu_cores' => 4, 'storage_gb' => 125, 'usage' => 'dedicated-site',
            'max_environments' => 3, 'max_development_environments' => 1,
            'max_staging_environments' => 2, 'max_production_environments' => 0,
            'monthly_cost' => 3750, 'monthly_price' => 4000, 'yearly_price' => 45000];
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 0, 'currency' => 'gbp', 'sizes' => [$size],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('provider_size_catalog', ['currency' => 'GBP', 'version' => 1]);
        $this->assertDatabaseHas('provider_sizes', $size);
        $id = DB::table('provider_sizes')->value('id');
        $size['name'] = 'Rock 8 updated';
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 1, 'currency' => 'GBP', 'sizes' => [['id' => $id] + $size],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('provider_sizes', ['id' => $id, 'name' => 'Rock 8 updated']);
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 2, 'currency' => 'GBP',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('provider_sizes', 0);
    }

    /**
     * Persist only valid size caps and retain referenced size identities.
     *
     * @return void
     */
    public function test_hosting_size_limits_are_validated_and_protect_referenced_sizes(): void
    {
        $size = ['provider' => 'Katapult', 'name' => 'Rock 8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 125, 'usage' => 'shared', 'max_environments' => 3, 'monthly_cost' => 3750,
            'hosting_size_limits' => ['development' => ['basic' => 2, 'standard' => 0]]];
        $url = route('infrastructure.provider-sizes.update');
        $this->put($url, ['catalog_ready' => 1, 'version' => 0, 'currency' => 'GBP', 'sizes' => [$size]])
            ->assertSessionHasNoErrors();
        $saved = ProviderSize::firstOrFail();
        $this->assertSame(['development' => ['basic' => 2]], $saved->hosting_size_limits);
        $policy = $saved->hostingSizePolicy();
        $this->assertSame(2, $policy['development']['basic']['max_environments']);
        $this->assertSame(0, $policy['development']['standard']['max_environments']);
        $this->assertSame(EnvironmentSizes::options()['development'][0]['allocation'], $policy['development']['basic']['resources']);
        $this->get(route('infrastructure.provider-sizes'))->assertOk()->assertSee('Optional limits by hosting size');
        $size['id'] = $saved->id;
        $size['hosting_size_limits'] = ['development' => ['unknown' => 1]];
        $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'currency' => 'GBP', 'sizes' => [$size]])
            ->assertSessionHasErrors('sizes');
        $catalog = EnvironmentSizes::defaults();
        $catalog['development'] = array_values(array_filter($catalog['development'], fn ($entry): bool => $entry['id'] !== 'basic'));
        $this->put(route('infrastructure.sizes.update'), ['sizes' => $catalog])->assertSessionHasErrors('sizes');
    }

    /**
     * Fail closed when the provider catalog needed to synchronize size edits is missing.
     *
     * @return void
     */
    public function test_environment_size_update_requires_the_provider_catalog_lock(): void
    {
        DB::table('provider_size_catalog')->where('id', 1)->delete();
        $catalog = EnvironmentSizes::defaults();
        $catalog['development'][0]['name'] = 'Changed';

        $this->put(route('infrastructure.sizes.update'), ['sizes' => $catalog])->assertServiceUnavailable();
        $this->assertSame('Basic', EnvironmentSizes::current()['development'][0]['name']);
    }

    /**
     * Reject stale writes, invalid limits and unconfirmed currency changes.
     *
     * @return void
     */
    public function test_catalog_rejects_unsafe_or_stale_updates(): void
    {
        $size = ['provider' => 'Katapult', 'name' => 'Rock 8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 125, 'usage' => 'shared', 'max_environments' => 3, 'monthly_cost' => 3750];
        $url = route('infrastructure.provider-sizes.update');
        $this->put($url, ['catalog_ready' => 1, 'version' => 0, 'currency' => 'GBP', 'sizes' => [$size]])
            ->assertSessionHasNoErrors();
        $size['id'] = DB::table('provider_sizes')->value('id');
        $this->put($url, ['catalog_ready' => 1, 'version' => 0, 'currency' => 'GBP', 'sizes' => [$size]])
            ->assertSessionHasErrors('sizes');
        $this->put(route('settings.currency.update'), ['currency' => 'USD', 'expected_currency' => 'GBP'])
            ->assertSessionHasNoErrors();
        $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'currency' => 'USD', 'sizes' => [$size]])
            ->assertSessionHasErrors('currency');
        $invalid = $size;
        $invalid['max_environments'] = 0;
        $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'currency' => 'GBP', 'sizes' => [$invalid]])
            ->assertSessionHasErrors('sizes.0.max_environments');
        $invalid = $size;
        $invalid['max_development_environments'] = -1;
        $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'currency' => 'GBP', 'sizes' => [$invalid]])
            ->assertSessionHasErrors('sizes.0.max_development_environments');
        $this->put($url, ['version' => 1, 'currency' => 'GBP'])->assertSessionHasErrors('catalog_ready');
        $this->assertDatabaseHas('provider_size_catalog', ['currency' => 'GBP', 'version' => 1]);
        $this->assertDatabaseHas('provider_sizes', ['id' => $size['id'], 'max_environments' => 3]);
        $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'currency' => 'USD', 'repriced' => 1, 'sizes' => [$size]])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('provider_size_catalog', ['currency' => 'USD', 'version' => 2]);
    }

    /**
     * Keep infrastructure pricing available only to management super administrators.
     *
     * @return void
     */
    public function test_provider_sizes_require_super_admin(): void
    {
        $user = User::create(['name' => 'Manager', 'role' => PortalRole::OrganizationManager,
            'email' => 'org-manager@example.test', 'password' => 'example-password']);
        $this->actingAs($user, 'web')->get(route('infrastructure.provider-sizes'))->assertForbidden();
        $this->put(route('infrastructure.provider-sizes.update'), [])->assertForbidden();
    }

    /**
     * Explain missing catalog migrations rather than exposing a database error.
     *
     * @return void
     */
    public function test_catalog_explains_a_missing_migration(): void
    {
        Schema::drop('provider_sizes');
        $this->get(route('infrastructure.provider-sizes'))->assertStatus(503)
            ->assertSeeText('Run php artisan migrate and try again.');
        $this->put(route('infrastructure.provider-sizes.update'), [])->assertStatus(503)
            ->assertSeeText('Run php artisan migrate and try again.');
    }
}
