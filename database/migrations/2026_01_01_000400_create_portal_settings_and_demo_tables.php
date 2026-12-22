<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create instance-wide portal settings and the demo site tables, both of which reference sites.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('portal_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('portal_name', 80);
            $table->string('logo_path')->nullable();
            $table->string('base_domain', 233)->nullable();
            $table->string('support_email', 254)->nullable();
            $table->text('support_url')->nullable();
            $table->timestamp('setup_completed_at')->nullable();
            $table->boolean('management_require_mfa')->default(false);
            $table->unsignedSmallInteger('log_retention_days')->default(30);
            $table->json('backup_policies')->nullable();
            $table->string('default_backup_location', 80)->nullable();
            $table->json('environment_sizes')->nullable();
            foreach (['operator', 'customer'] as $audience) {
                $table->string($audience.'_mailer', 64)->nullable();
                $table->string($audience.'_mail_from', 254)->nullable();
                $table->string($audience.'_mail_from_name', 120)->nullable();
            }
            $table->boolean('customer_portals_enabled')->default(false);
            $table->boolean('wordpress_hosting_enabled')->default(true);
            $table->boolean('demo_site_enabled')->default(false);
            $table->foreignUlid('demo_source_site_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->unsignedBigInteger('demo_lifetime_seconds')->default(3600);
            $table->json('demo_reset_tables')->nullable();
            $table->timestamps();
        });
        Schema::create('demo_credentials', function (Blueprint $table): void {
            $table->uuid('demo_id')->primary();
            $table->foreignId('api_token_id')->constrained()->cascadeOnDelete();
            $table->text('ciphertext')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('submission_started_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('demo_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('api_token_id')->nullable()->constrained()->nullOnDelete();
            $table->string('idempotency_hash', 64);
            $table->foreignUlid('source_site_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->foreignId('source_environment_id')->nullable()->constrained('site_environments')->nullOnDelete();
            $table->foreignUlid('site_id')->nullable()->unique()->constrained('sites')->nullOnDelete();
            $table->foreignId('worker_connection_id')->constrained()->restrictOnDelete();
            $table->string('worker_size_id', 64)->nullable();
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
     * Drop the portal settings and demo tables.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['demo_requests', 'demo_credentials', 'portal_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
