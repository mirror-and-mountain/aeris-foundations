<?php

use Illuminate\Database\Migrations\Migration;
use MM\Aeris\Features\Models\FeatureConfiguration;

return new class extends Migration
{
    /**
     * Rename Customer Portals configuration to Customer Services and move retention to WordPress Hosting.
     *
     * @return void
     */
    public function up(): void
    {
        foreach (FeatureConfiguration::where('feature', 'aeris.customer-portals')->get() as $row) {
            $settings = $row->settings;
            if (array_key_exists('retention_days', $settings)) {
                FeatureConfiguration::updateOrCreate(['feature' => 'service:wordpress-hosting', 'scope_key' => $row->scope_key],
                    ['organization_id' => $row->organization_id, 'settings' => ['retention_days' => $settings['retention_days']]]);
                unset($settings['retention_days']);
            }
            $row->forceFill(['feature' => 'aeris.customer-services', 'settings' => $settings])->save();
        }
    }

    /**
     * Restore the Customer Portals configuration with retention as a feature setting.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (FeatureConfiguration::where('feature', 'service:wordpress-hosting')->get() as $service) {
            $feature = FeatureConfiguration::where('feature', 'aeris.customer-services')->where('scope_key', $service->scope_key)->first();
            if ($feature !== null && array_key_exists('retention_days', $service->settings)) {
                $feature->forceFill(['settings' => $feature->settings + ['retention_days' => $service->settings['retention_days']]])->save();
            }
            $service->delete();
        }
        FeatureConfiguration::where('feature', 'aeris.customer-services')->update(['feature' => 'aeris.customer-portals']);
    }
};
