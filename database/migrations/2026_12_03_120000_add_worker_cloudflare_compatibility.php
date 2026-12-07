<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist worker capability observations independently of portal integrations.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->boolean('cloudflare_compatible')->nullable();
            $table->timestamp('cloudflare_checked_at')->nullable();
            $table->json('cloudflare_connector_status')->nullable();
            $table->text('cloudflare_error')->nullable();
        });
    }

    /**
     * Remove the saved capability observations.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->dropColumn(['cloudflare_compatible', 'cloudflare_checked_at', 'cloudflare_connector_status', 'cloudflare_error']);
        });
    }
};
