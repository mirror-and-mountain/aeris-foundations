<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Default new workers to local addressing while preserving existing tunnel assignments.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->boolean('cloudflare_enabled')->default(false);
        });
        DB::table('worker_connections')->whereIn('id', DB::table('cloudflare_deployments')
            ->whereNotNull('worker_connection_id')->select('worker_connection_id'))
            ->update(['cloudflare_enabled' => true]);
    }

    /**
     * Remove the explicit worker addressing choice.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->dropColumn('cloudflare_enabled');
        });
    }
};
