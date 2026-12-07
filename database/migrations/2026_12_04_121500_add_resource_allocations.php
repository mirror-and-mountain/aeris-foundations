<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->json('resource_allocation')->nullable();
        });
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->json('resource_status')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_environments', fn (Blueprint $table) => $table->dropColumn('resource_allocation'));
        Schema::table('worker_connections', fn (Blueprint $table) => $table->dropColumn('resource_status'));
    }
};
