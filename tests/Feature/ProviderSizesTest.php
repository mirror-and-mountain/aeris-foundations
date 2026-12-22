<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MM\Aeris\Enums\PortalRole;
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
        $page = $this->get(route('infrastructure.provider-sizes'))->assertOk()
            ->assertSee('Provider machine sizes')->assertSee('Available for environments')
            ->assertSee('Cap environments by type (optional)')->assertDontSee('hosting_size_limits')
            ->assertDontSee('Costs and suggested prices')->assertDontSee('Instance currency')
            ->assertDontSee('Provider cost / month')->assertDontSee('Suggested operator price')
            ->assertDontSee('name="repriced"', false);
        $page->assertSeeInOrder(['x-model="size.provider"', 'x-model="size.name"', 'x-model="size.usage"', 'x-model="size.package_id"'], false)
            ->assertDontSee("size.usage === 'shared'", false)
            ->assertSee('servers host environments for many sites and customers');
        foreach (['monthly_cost', 'monthly_price', 'yearly_price'] as $column) {
            $this->assertFalse(Schema::hasColumn('provider_sizes', $column));
        }
        $this->assertFalse(Schema::hasColumn('provider_size_catalog', 'currency'));
        $size = ['provider' => 'Katapult', 'name' => 'Rock 8', 'package_id' => 'rock-8',
            'memory_gb' => 8, 'cpu_cores' => 4, 'storage_gb' => 125, 'usage' => 'dedicated',
            'max_development_environments' => 1,
            'max_staging_environments' => 2, 'max_production_environments' => 0];
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 0, 'sizes' => [$size],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('provider_size_catalog', ['version' => 1]);
        $this->assertDatabaseHas('provider_sizes', $size);
        $id = DB::table('provider_sizes')->value('id');
        $size['name'] = 'Rock 8 updated';
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 1, 'sizes' => [['id' => $id] + $size],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('provider_sizes', ['id' => $id, 'name' => 'Rock 8 updated']);
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 2,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('provider_sizes', 0);
    }

    /**
     * Derive usable capacity from CPU and memory and reject the removed manual limits.
     *
     * @return void
     */
    public function test_capacity_is_derived_from_machine_resources(): void
    {
        $this->assertSame(['cpu_millis' => 3600, 'memory_mb' => 7373], ProviderSize::usableFor(4, 8));
        $this->assertSame(['cpu_millis' => 750, 'memory_mb' => 768], ProviderSize::usableFor(1, 1));
        $size = ['provider' => 'Katapult', 'name' => 'Rock 8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 125, 'usage' => 'shared'];
        $url = route('infrastructure.provider-sizes.update');
        foreach ([['max_environments' => 3], ['hosting_size_limits' => ['development' => ['basic' => 1]]],
            ['usage' => 'dedicated-organization'], ['usage' => 'dedicated-site'],
            ['monthly_cost' => 3750], ['monthly_price' => 4000], ['yearly_price' => 45000]] as $removed) {
            $this->put($url, ['catalog_ready' => 1, 'version' => 0, 'sizes' => [array_replace($size, $removed)]])
                ->assertSessionHasErrors();
        }
        $this->put($url, ['catalog_ready' => 1, 'version' => 0, 'sizes' => [$size]])
            ->assertSessionHasNoErrors();
        $this->assertSame(['cpu_millis' => 3600, 'memory_mb' => 7373], ProviderSize::firstOrFail()->usableCapacity());
    }

    /**
     * Reject stale writes and invalid limits without coupling machine sizes to currency.
     *
     * @return void
     */
    public function test_catalog_rejects_unsafe_or_stale_updates(): void
    {
        $size = ['provider' => 'Katapult', 'name' => 'Rock 8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 125, 'usage' => 'shared'];
        $url = route('infrastructure.provider-sizes.update');
        $this->put($url, ['catalog_ready' => 1, 'version' => 0, 'sizes' => [$size]])
            ->assertSessionHasNoErrors();
        $size['id'] = DB::table('provider_sizes')->value('id');
        $this->put($url, ['catalog_ready' => 1, 'version' => 0, 'sizes' => [$size]])
            ->assertSessionHasErrors('sizes');
        $this->put(route('settings.currency.update'), ['currency' => 'GBP', 'expected_currency' => 'USD'])
            ->assertSessionHasNoErrors();
        $invalid = $size;
        $invalid['max_development_environments'] = -1;
        $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'sizes' => [$invalid]])
            ->assertSessionHasErrors('sizes.0.max_development_environments');
        $this->put($url, ['version' => 1])->assertSessionHasErrors('catalog_ready');
        $this->assertDatabaseHas('provider_size_catalog', ['version' => 1]);
        $this->assertDatabaseHas('provider_sizes', ['id' => $size['id'], 'name' => 'Rock 8']);
        $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'sizes' => [$size]])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('provider_size_catalog', ['version' => 2]);
    }

    /**
     * Keep machine-size configuration available only to management super administrators.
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
