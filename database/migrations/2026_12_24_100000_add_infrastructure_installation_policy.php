<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record the capacity policy selected for each preparation run.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->text('installation_policy')->nullable();
        });
    }

    /**
     * Remove the recorded installation policy.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->dropColumn('installation_policy');
        });
    }
};
