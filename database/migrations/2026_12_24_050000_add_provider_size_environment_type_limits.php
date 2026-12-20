<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add optional per-type limits to provider sizes.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('provider_sizes', function (Blueprint $table): void {
            $table->unsignedInteger('max_development_environments')->default(0);
            $table->unsignedInteger('max_staging_environments')->default(0);
            $table->unsignedInteger('max_production_environments')->default(0);
        });
    }

    /**
     * Remove the per-type limits.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('provider_sizes', function (Blueprint $table): void {
            $table->dropColumn(['max_development_environments', 'max_staging_environments', 'max_production_environments']);
        });
    }
};
