<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store operator-defined, non-secret worker preparation profiles.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('provisioning_profile_catalog', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('version')->default(0);
        });
        DB::table('provisioning_profile_catalog')->insert(['id' => 1]);
        Schema::create('provisioning_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->foreignId('provider_size_id')->constrained('provider_sizes')->restrictOnDelete();
            $table->unsignedInteger('system_disk_gb');
            $table->unsignedInteger('api_port');
            $table->unsignedInteger('site_cpu_millis');
            $table->unsignedInteger('site_memory_mb');
            $table->unsignedInteger('site_disk_mb');
            $table->timestamps();
        });
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->text('profile_payload')->nullable();
            $table->string('profile_name', 100)->nullable();
            $table->string('provider_package_id', 100)->nullable();
        });
    }

    /**
     * Remove profile definitions and preparation snapshots.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->dropColumn(['profile_payload', 'profile_name', 'provider_package_id']);
        });
        Schema::dropIfExists('provisioning_profiles');
        Schema::dropIfExists('provisioning_profile_catalog');
    }
};
