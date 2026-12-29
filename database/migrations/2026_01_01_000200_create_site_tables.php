<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create sites, their environments and the site operation journals.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('slug', 41)->unique();
            $table->string('application', 32);
            $table->string('title');
            $table->foreignUlid('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('organization_domain_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->json('resource_plan')->nullable();
            $table->boolean('reserve_all_environments')->default(false);
            $table->string('backup_location')->nullable();
            $table->timestamp('emergency_stop_requested_at')->nullable();
            $table->json('emergency_stop_results')->nullable();
            $table->uuid('analytics_team_id')->nullable()->unique();
            $table->timestamps();
        });
        Schema::create('site_environments', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->restrictOnDelete();
            $table->string('name', 32);
            $table->string('title')->nullable();
            $table->string('worker_site_slug', 41)->nullable();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('worker_claim_confirmed')->default(true);
            $table->unsignedInteger('port')->nullable();
            $table->string('url', 261)->nullable();
            $table->string('pending_url', 261)->nullable();
            $table->string('runtime_version', 128)->nullable();
            $table->json('size_snapshot')->nullable();
            $table->json('resource_allocation')->nullable();
            $table->string('status');
            $table->text('error')->nullable();
            $table->unsignedBigInteger('status_revision')->default(0);
            $table->boolean('worker_deletion_pending')->default(false);
            $table->string('worker_action_pending', 80)->nullable();
            $table->timestamp('status_checked_at')->nullable();
            $table->text('status_check_error')->nullable();
            $table->uuid('status_check_lease')->nullable();
            $table->timestamp('status_check_expires_at')->nullable()->index();
            $table->timestamp('status_check_due_at')->nullable()->index();
            $table->timestamp('status_check_started_at')->nullable();
            $table->string('issue_action', 64)->nullable();
            $table->text('issue_reason')->nullable();
            $table->boolean('issue_definite')->default(false);
            $table->timestamp('issue_at')->nullable();
            $table->timestamp('scheduled_backup_attempted_at')->nullable();
            $table->text('scheduled_backup_error')->nullable();
            $table->boolean('uptime_enabled')->default(false);
            $table->uuid('uptime_token')->nullable();
            $table->unsignedBigInteger('uptime_sequence')->default(0);
            $table->json('uptime_status')->nullable();
            $table->string('uptime_error')->nullable();
            $table->json('ssh_public_keys')->nullable();
            $table->boolean('ssh_reconcile_pending')->default(false);
            $table->boolean('ssh_shutdown_pending')->default(false);
            $table->text('ssh_reconcile_error')->nullable();
            $table->unsignedInteger('ssh_reconcile_attempts')->default(0);
            $table->timestamp('ssh_reconcile_retry_at')->nullable();
            $table->uuid('analytics_website_id')->nullable()->unique();
            $table->char('analytics_applied', 64)->nullable();
            $table->timestamps();
            $table->unique(['site_id', 'name']);
        });
        Schema::create('site_address_claims', function (Blueprint $table): void {
            $table->id();
            $table->string('hostname', 253)->unique();
            $table->foreignId('site_environment_id')->constrained()->cascadeOnDelete();
        });
        Schema::create('site_sync_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            $table->string('destination');
            $table->json('selection')->nullable();
            $table->json('placement')->nullable();
            $table->string('state')->default('queued');
            $table->string('phase')->nullable();
            $table->uuid('safety_backup_id')->nullable()->index();
            $table->unsignedBigInteger('operation_generation')->default(0);
            $table->boolean('cancel_requested')->default(false);
            $table->text('error')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->text('error_detail')->nullable();
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamp('failing_since')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'state']);
        });
        Schema::create('site_recoveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUlid('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind');
            $table->foreignId('destination_worker_id')->nullable()->constrained('worker_connections')->nullOnDelete();
            $table->string('state')->default('queued');
            $table->string('phase')->default('queued');
            $table->json('environments');
            $table->json('routing');
            $table->boolean('manual_routing_confirmed')->default(false);
            $table->unsignedBigInteger('operation_generation')->default(0);
            $table->text('error')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->text('error_detail')->nullable();
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamp('failing_since')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'state']);
            $table->index(['destination_worker_id', 'state']);
        });
        Schema::create('site_backups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUlid('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUlid('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_environment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('site_recovery_id')->nullable()->constrained('site_recoveries')->nullOnDelete();
            $table->string('worker_site_slug', 41);
            $table->string('site_slug', 41);
            $table->string('environment', 32);
            $table->string('provenance')->default('manual');
            $table->string('reservation_action')->default('backup');
            $table->boolean('keep_stopped')->default(false);
            $table->string('storage_disk')->default('local');
            $table->string('state')->default('queued');
            $table->string('phase')->default('queued');
            $table->unsignedBigInteger('size')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->boolean('worker_cleanup_pending')->default(false);
            $table->timestamp('transfer_cancel_requested_at')->nullable();
            $table->text('error')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->text('error_detail')->nullable();
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamp('failing_since')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'state']);
            $table->index(['site_environment_id', 'state']);
            $table->index(['site_environment_id', 'provenance', 'state'], 'backup_retention_lookup');
        });
        Schema::create('runtime_upgrade_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->ulid('organization_id')->nullable();
            $table->foreignId('site_environment_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('worker_connection_id');
            $table->string('worker_site_slug', 41);
            $table->string('version', 128);
            $table->string('reference');
            $table->string('previous_version', 128);
            $table->string('previous_reference');
            $table->json('placement');
            $table->string('state');
            $table->string('phase');
            $table->string('outcome')->nullable();
            $table->uuid('recovery_id')->nullable();
            $table->text('error')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->text('error_detail')->nullable();
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamp('failing_since')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'state']);
        });
    }

    /**
     * Drop the site tables.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['runtime_upgrade_runs', 'site_backups', 'site_recoveries', 'site_sync_runs', 'site_address_claims',
            'site_environments', 'sites'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
