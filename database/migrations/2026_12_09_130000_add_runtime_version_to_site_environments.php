<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Retain the runtime version reported by environment status checks.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->string('runtime_version', 128)->nullable();
        });
    }

    /**
     * Remove the recorded runtime version.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->dropColumn('runtime_version');
        });
    }
};
