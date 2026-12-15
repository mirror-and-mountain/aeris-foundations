<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Remove sites without an organization and the retired local-site and organization feature flags.
     *
     * @return void
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::table('sites')->whereNull('organization_id')->chunkById(200, function ($sites): void {
                $this->deleteSites($sites->pluck('id')->all());
            });
        });

        $columns = array_values(array_filter(['organizations_enabled', 'local_site_creation_enabled'],
            fn (string $column): bool => Schema::hasColumn('portal_settings', $column)));
        if ($columns !== []) {
            Schema::table('portal_settings', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }

    /**
     * Restore the retired portal setting columns; deleted sites cannot be restored.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('portal_settings', 'organizations_enabled')) {
                $table->boolean('organizations_enabled')->nullable();
            }
            if (! Schema::hasColumn('portal_settings', 'local_site_creation_enabled')) {
                $table->boolean('local_site_creation_enabled')->nullable();
            }
        });
    }

    /**
     * Delete sites and the environment records whose foreign keys restrict site deletion.
     *
     * @param  array<int, int>  $siteIds  Sites without an organization.
     * @return void
     */
    private function deleteSites(array $siteIds): void
    {
        $environmentIds = DB::table('site_environments')->whereIn('site_id', $siteIds)->pluck('id')->all();
        if ($environmentIds !== []) {
            foreach (['cloudflare_routes', 'cloudflare_hostnames'] as $table) {
                if (Schema::hasColumn($table, 'site_environment_id')) {
                    DB::table($table)->whereIn('site_environment_id', $environmentIds)->update(['site_environment_id' => null]);
                }
            }
            if (Schema::hasTable('cloudflare_ssh_hostnames')) {
                DB::table('cloudflare_ssh_hostnames')->whereIn('site_environment_id', $environmentIds)->delete();
            }
            DB::table('site_environments')->whereIn('id', $environmentIds)->delete();
        }
        DB::table('sites')->whereIn('id', $siteIds)->delete();
    }
};
