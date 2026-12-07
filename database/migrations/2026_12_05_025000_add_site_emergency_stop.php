<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->timestamp('emergency_stop_requested_at')->nullable();
            $table->json('emergency_stop_results')->nullable();
        });
        Schema::table('site_sync_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('operation_generation')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('site_sync_runs', function (Blueprint $table): void {
            $table->dropColumn('operation_generation');
        });
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['emergency_stop_requested_at', 'emergency_stop_results']);
        });
    }
};
