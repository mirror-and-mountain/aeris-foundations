<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist demo ownership and recovery state independently of credentials.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('demo_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('api_token_id')->nullable()->constrained()->nullOnDelete();
            $table->string('idempotency_hash', 64);
            $table->foreignUlid('source_site_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->foreignId('source_environment_id')->nullable()->constrained('site_environments')->nullOnDelete();
            $table->foreignUlid('site_id')->nullable()->unique()->constrained('sites')->nullOnDelete();
            $table->foreignId('worker_connection_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('backup_id')->nullable()->constrained('site_backups')->restrictOnDelete();
            $table->uuid('restore_id')->unique();
            $table->string('slug', 41)->unique();
            $table->string('source_slug', 41);
            $table->string('url', 2048);
            $table->json('resources');
            $table->json('reset_tables');
            $table->unsignedBigInteger('lifetime_seconds');
            $table->timestamp('provision_by')->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->string('state')->default('queued');
            $table->string('phase')->default('backup');
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['api_token_id', 'idempotency_hash']);
        });
    }

    /**
     * Remove demo request state.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('demo_requests');
    }
};
