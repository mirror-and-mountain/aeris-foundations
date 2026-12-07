<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Default sites to hybrid reservations, with an explicit full-capacity option.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->boolean('reserve_all_environments')->default(false));
    }

    /**
     * Remove the portal copy of the worker-owned reservation policy.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('reserve_all_environments'));
    }
};
