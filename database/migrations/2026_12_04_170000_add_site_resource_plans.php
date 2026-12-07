<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store approved future-environment reservations without changing existing sites.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->json('resource_plan')->nullable());
    }

    /**
     * Remove the portal's copy of worker-owned resource reservations.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('resource_plan'));
    }
};
