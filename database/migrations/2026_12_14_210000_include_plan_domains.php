<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Replace catalogue domain pricing with explicit hosting-plan inclusions.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->json('included_domains')->nullable();
        });
        DB::table('portal_plans')->orderBy('id')->eachById(function (object $plan): void {
            $prices = json_decode($plan->domain_prices ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $environments = json_decode($plan->environments, true, flags: JSON_THROW_ON_ERROR);
            DB::table('portal_plans')->where('id', $plan->id)->update([
                'included_domains' => json_encode(array_values(array_intersect(array_keys($prices), array_keys($environments))), JSON_THROW_ON_ERROR),
            ]);
        });
    }

    /**
     * Retain original pricing data when rolling back the inclusion field.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->dropColumn('included_domains');
        });
    }
};
