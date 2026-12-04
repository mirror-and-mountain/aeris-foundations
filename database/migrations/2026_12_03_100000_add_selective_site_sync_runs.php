<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist approved selections and their safety snapshot before dispatch.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('site_sync_runs', function (Blueprint $table): void {
            $table->json('selection')->nullable();
            $table->json('placement')->nullable();
            $table->string('phase')->nullable();
            $table->uuid('safety_backup_id')->nullable()->index();
        });
    }

    /**
     * Remove the selective synchronization journal metadata.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('site_sync_runs', function (Blueprint $table): void {
            $table->dropColumn(['selection', 'placement', 'phase', 'safety_backup_id']);
        });
    }
};
