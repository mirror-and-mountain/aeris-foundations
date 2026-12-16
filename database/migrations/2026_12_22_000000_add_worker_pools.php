<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add opt-in infrastructure policies without changing existing worker placement.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->boolean('worker_pools_enabled')->default(false);
        });
        Schema::create('worker_pools', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('mode', 32);
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('minimum_spare_workers')->default(1);
            $table->unsignedInteger('maximum_workers')->default(10);
            $table->unsignedBigInteger('spare_cpu_millis')->default(0);
            $table->unsignedBigInteger('spare_memory_mb')->default(0);
            $table->unsignedBigInteger('spare_disk_mb')->default(0);
            $table->timestamps();
        });
        foreach (['worker_connections', 'portal_plans'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('worker_pool_id')->nullable()->constrained()->restrictOnDelete();
            });
        }
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->boolean('pool_runtime_ready')->nullable();
            $table->timestamp('pool_runtime_checked_at')->nullable();
        });
    }

    /**
     * Remove policy fields while retaining workers, sites and hosting plans.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->dropColumn(['pool_runtime_ready', 'pool_runtime_checked_at']);
        });
        foreach (['portal_plans', 'worker_connections'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('worker_pool_id');
            });
        }
        Schema::dropIfExists('worker_pools');
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->dropColumn('worker_pools_enabled');
        });
    }
};
