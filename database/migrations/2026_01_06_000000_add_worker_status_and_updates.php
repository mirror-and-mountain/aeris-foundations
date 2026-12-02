<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store observations separately from bundle registration metadata.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->string('installed_version', 100)->nullable();
            $table->boolean('updates_supported')->default(false);
            $table->string('connection_status')->default('unknown');
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->text('connection_error')->nullable();
            $table->string('update_state')->default('idle');
            $table->string('update_version', 100)->nullable();
            $table->timestamp('update_checked_at')->nullable();
            $table->text('update_error')->nullable();
        });
    }

    /**
     * Remove worker observation fields.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->dropColumn(['installed_version', 'updates_supported', 'connection_status', 'checked_at', 'last_seen_at', 'connection_error', 'update_state', 'update_version', 'update_checked_at', 'update_error']);
        });
    }
};
