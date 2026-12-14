<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record the latest failed environment operation and pace SSH retries.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->string('issue_action', 64)->nullable();
            $table->text('issue_reason')->nullable();
            $table->boolean('issue_definite')->default(false);
            $table->timestamp('issue_at')->nullable();
            $table->unsignedInteger('ssh_reconcile_attempts')->default(0);
            $table->timestamp('ssh_reconcile_retry_at')->nullable();
        });
    }

    /**
     * Remove issue and retry tracking.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->dropColumn(['issue_action', 'issue_reason', 'issue_definite', 'issue_at', 'ssh_reconcile_attempts', 'ssh_reconcile_retry_at']);
        });
    }
};
