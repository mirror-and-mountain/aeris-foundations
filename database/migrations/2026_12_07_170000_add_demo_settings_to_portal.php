<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the portal-wide demo feature and its source settings.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->boolean('demo_site_enabled')->default(false);
            $table->foreignUlid('demo_source_site_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->unsignedBigInteger('demo_lifetime_seconds')->default(3600);
            $table->json('demo_reset_tables')->nullable();
        });
    }

    /**
     * Remove demo settings.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('demo_source_site_id');
            $table->dropColumn(['demo_site_enabled', 'demo_lifetime_seconds', 'demo_reset_tables']);
        });
    }
};
