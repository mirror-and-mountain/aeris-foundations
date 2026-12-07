<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the portal-managed environment size catalog.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_settings', fn (Blueprint $table) => $table->json('environment_sizes')->nullable());
        Schema::table('site_environments', fn (Blueprint $table) => $table->json('size_snapshot')->nullable());
    }

    /**
     * Remove the environment size catalog.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_settings', fn (Blueprint $table) => $table->dropColumn('environment_sizes'));
        Schema::table('site_environments', fn (Blueprint $table) => $table->dropColumn('size_snapshot'));
    }
};
