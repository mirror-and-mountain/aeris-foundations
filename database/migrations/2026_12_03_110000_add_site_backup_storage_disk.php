<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Preserve the original local disk for existing backup records.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('site_backups', function (Blueprint $table): void {
            $table->string('storage_disk')->default('local');
        });
    }

    /**
     * Remove the saved disk reference.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('site_backups', function (Blueprint $table): void {
            $table->dropColumn('storage_disk');
        });
    }
};
