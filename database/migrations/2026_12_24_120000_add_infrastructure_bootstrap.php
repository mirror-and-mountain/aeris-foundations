<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track short-lived bootstrap credentials and private run-specific bundles.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->char('bootstrap_token_hash', 64)->nullable()->index();
            $table->text('bootstrap_token_encrypted')->nullable();
            $table->timestamp('bootstrap_token_expires_at')->nullable();
            $table->timestamp('bootstrap_token_used_at')->nullable();
            $table->string('bundle_state', 16)->default('pending');
            $table->text('bundle_error')->nullable();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    /**
     * Remove bootstrap credentials and bundle tracking without affecting workers.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('worker_connection_id');
            $table->dropIndex(['bootstrap_token_hash']);
            $table->dropColumn([
                'bootstrap_token_hash', 'bootstrap_token_encrypted', 'bootstrap_token_expires_at',
                'bootstrap_token_used_at', 'bundle_state', 'bundle_error',
            ]);
        });
    }
};
