<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist each site's backup destination independently of its environments.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->string('backup_location')->nullable();
        });
    }

    /**
     * Remove the site-level backup destination.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('backup_location');
        });
    }
};
