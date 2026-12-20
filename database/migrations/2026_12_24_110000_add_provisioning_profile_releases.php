<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store optional per-profile releases and immutable preparation snapshots.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('provisioning_profiles', function (Blueprint $table): void {
            $table->string('worker_version', 100)->nullable();
            $table->string('runtime_version', 100)->nullable();
            $table->string('runtime_reference', 160)->nullable();
        });
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->text('release_snapshot')->nullable();
        });
    }

    /**
     * Remove release selections without changing worker installations.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->dropColumn('release_snapshot');
        });
        Schema::table('provisioning_profiles', function (Blueprint $table): void {
            $table->dropColumn(['worker_version', 'runtime_version', 'runtime_reference']);
        });
    }
};
