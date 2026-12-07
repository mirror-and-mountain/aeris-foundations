<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the retired colour palette; the portal now offers light and dark themes per user.
     *
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasColumn('portal_settings', 'palette')) {
            Schema::table('portal_settings', function (Blueprint $table): void {
                $table->dropColumn('palette');
            });
        }
    }

    /**
     * Restore the palette column with its former default.
     *
     * @return void
     */
    public function down(): void
    {
        if (! Schema::hasColumn('portal_settings', 'palette')) {
            Schema::table('portal_settings', function (Blueprint $table): void {
                $table->string('palette', 20)->default('forest');
            });
        }
    }
};
