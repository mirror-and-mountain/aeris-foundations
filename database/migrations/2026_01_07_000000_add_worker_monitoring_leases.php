<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add bounded monitoring leases and an observation concurrency fence.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->uuid('status_fence')->nullable();
            $table->uuid('status_check_lease')->nullable();
            $table->timestamp('status_check_expires_at')->nullable()->index();
            $table->timestamp('status_check_due_at')->nullable()->index();
            $table->timestamp('status_check_started_at')->nullable();
            $table->string('updates_unavailable_reason', 300)->nullable();
        });
    }

    /**
     * Remove monitoring scheduling metadata.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->dropColumn(['status_fence', 'status_check_lease', 'status_check_expires_at', 'status_check_due_at', 'status_check_started_at', 'updates_unavailable_reason']);
        });
    }
};
