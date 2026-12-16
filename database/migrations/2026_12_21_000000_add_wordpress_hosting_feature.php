<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MM\Aeris\Features\Models\FeatureConfiguration;

return new class extends Migration
{
    /**
     * Preserve existing hosting installations while requiring a customer-service opt-in for new installations.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->boolean('wordpress_hosting_enabled')->default(true);
        });

        if (DB::table('portal_plans')->where('service_type', 'wordpress-hosting')->exists()
            || DB::table('portal_site_requests')->exists()) {
            $configuration = FeatureConfiguration::firstOrNew(['feature' => 'service:wordpress-hosting', 'scope_key' => 'operator']);
            $configuration->settings = array_replace($configuration->settings ?? [], ['enabled' => true]);
            $configuration->saveOrFail();
        }
    }

    /**
     * Remove the portal feature flag without deleting hosting data or service settings.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->dropColumn('wordpress_hosting_enabled');
        });
    }
};
