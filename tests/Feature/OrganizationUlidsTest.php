<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MM\Aeris\Organizations\Models\Organization;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class OrganizationUlidsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Organizations and sites persist ULIDs and remain reachable through their management routes.
     *
     * @return void
     */
    public function test_organization_and_site_identifiers_are_persistent_ulids(): void
    {
        $this->setUpPortalAuthentication();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $organization = Organization::create(['name' => 'ULID organization', 'slug' => 'ulid-organization']);
        $site = $organization->sites()->create(['title' => 'ULID site', 'slug' => 'ulid-site']);
        $this->assertTrue(Str::isUlid($organization->id));
        $this->assertTrue(Str::isUlid($site->id));
        $this->assertSame($organization->id, $site->fresh()->organization_id);
        $this->assertSame($site->id, $site->fresh()->id);
        $this->get(route('organizations.show', $organization))->assertOk()->assertSee('ULID site');
        $this->get(route('organizations.sites.show', [$organization, $site]))->assertOk()->assertSee('ULID site');
    }

    /**
     * The pre-beta upgrade converts empty numeric keys and retains settings and foreign-key behavior.
     *
     * @return void
     */
    public function test_empty_numeric_schema_is_upgraded_without_resetting_settings(): void
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.ulid_upgrade' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('ulid_upgrade');
        Schema::clearResolvedInstance('db.schema');
        try {
            Schema::create('organizations', function (Blueprint $table): void {
                $table->id();
            });
            Schema::create('sites', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            });
            Schema::create('portal_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('portal_name');
                $table->foreignId('demo_source_site_id')->nullable()->constrained('sites')->nullOnDelete();
            });
            DB::table('portal_settings')->insert(['portal_name' => 'Keep this portal']);
            $migration = require __DIR__.'/../../database/migrations/2026_12_20_160000_use_ulids_for_organizations_and_sites.php';
            DB::table('organizations')->insert(['id' => 1]);
            try {
                $migration->up();
                $this->fail('The ULID upgrade must refuse populated organization tables.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('Remove all organizations and sites', $exception->getMessage());
            }
            DB::table('organizations')->delete();
            $migration->up();
            $organization = (string) Str::ulid();
            $site = (string) Str::ulid();
            DB::table('organizations')->insert(['id' => $organization]);
            DB::table('sites')->insert(['id' => $site, 'organization_id' => $organization]);
            DB::table('portal_settings')->update(['demo_source_site_id' => $site]);
            $this->assertSame($organization, DB::table('sites')->value('organization_id'));
            $this->assertSame('Keep this portal', DB::table('portal_settings')->value('portal_name'));
            DB::table('sites')->delete();
            $this->assertNull(DB::table('portal_settings')->value('demo_source_site_id'));
            $this->assertSame('restrict', Schema::getForeignKeys('sites')[0]['on_delete']);
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        } finally {
            DB::setDefaultConnection($default);
            Schema::clearResolvedInstance('db.schema');
            DB::purge('ulid_upgrade');
        }
    }
}
