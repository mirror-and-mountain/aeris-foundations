<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add bounded environment status monitoring metadata.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->timestamp('status_checked_at')->nullable();
            $table->text('status_check_error')->nullable();
            $table->uuid('status_check_lease')->nullable();
            $table->timestamp('status_check_expires_at')->nullable()->index();
            $table->timestamp('status_check_due_at')->nullable()->index();
            $table->timestamp('status_check_started_at')->nullable();
        });
    }

    /**
     * Remove environment status monitoring metadata.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->dropColumn(['status_checked_at', 'status_check_error', 'status_check_lease',
                'status_check_expires_at', 'status_check_due_at', 'status_check_started_at']);
        });
    }
};
