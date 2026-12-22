<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create locations, machine sizes, provisioning profiles, worker pools, worker connections and infrastructure runs.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('locations', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->timestamps();
        });
        Schema::create('provider_size_catalog', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('version')->default(0);
        });
        DB::table('provider_size_catalog')->insert(['id' => 1]);
        Schema::create('provider_sizes', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 100);
            $table->string('name', 100);
            $table->string('package_id', 100)->nullable();
            $table->unsignedInteger('memory_gb');
            $table->unsignedInteger('cpu_cores');
            $table->unsignedInteger('storage_gb');
            $table->string('usage', 32);
            $table->unsignedInteger('max_development_environments')->default(0);
            $table->unsignedInteger('max_staging_environments')->default(0);
            $table->unsignedInteger('max_production_environments')->default(0);
            $table->timestamps();
        });
        Schema::create('provisioning_connectors', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('repository', 200);
            $table->string('workflow', 255);
            $table->string('ref', 255);
            $table->string('environment', 255);
            $table->string('installation_id', 20)->nullable();
            $table->string('check_status', 32)->nullable();
            $table->string('check_visibility', 16)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('provisioning_profile_catalog', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('version')->default(0);
        });
        DB::table('provisioning_profile_catalog')->insert(['id' => 1]);
        Schema::create('provisioning_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->foreignId('provider_size_id')->constrained('provider_sizes')->restrictOnDelete();
            $table->foreignId('provisioning_connector_id')->nullable()->constrained('provisioning_connectors')->restrictOnDelete();
            $table->unsignedInteger('system_disk_gb');
            $table->unsignedInteger('api_port');
            $table->unsignedInteger('site_cpu_millis');
            $table->unsignedInteger('site_memory_mb');
            $table->unsignedInteger('site_disk_mb');
            $table->string('worker_version', 100)->nullable();
            $table->string('runtime_version', 100)->nullable();
            $table->string('runtime_reference', 160)->nullable();
            $table->timestamps();
        });
        Schema::create('worker_pools', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('mode', 32);
            $table->boolean('enabled')->default(true);
            $table->foreignId('provider_size_id')->constrained('provider_sizes')->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('minimum_spare_workers')->default(1);
            $table->unsignedInteger('maximum_workers')->default(10);
            $table->unsignedBigInteger('spare_cpu_millis')->default(0);
            $table->unsignedBigInteger('spare_memory_mb')->default(0);
            $table->unsignedBigInteger('spare_disk_mb')->default(0);
            $table->foreignId('automatic_profile_id')->nullable()->constrained('provisioning_profiles')->nullOnDelete();
            $table->json('automatic_addresses')->nullable();
            $table->timestamps();
            $table->unique(['provider_size_id', 'location_id']);
        });
        Schema::create('worker_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('url', 2048);
            $table->text('token');
            $table->string('server_label', 120)->nullable();
            $table->json('tags')->nullable();
            $table->foreignId('worker_pool_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('pool_runtime_ready')->nullable();
            $table->timestamp('pool_runtime_checked_at')->nullable();
            $table->text('tls_identity')->nullable();
            $table->timestamp('tls_expires_at')->nullable();
            $table->text('pending_tls_renewal')->nullable();
            $table->string('source_version')->nullable();
            $table->string('bundle_platform')->nullable();
            $table->string('installed_version', 100)->nullable();
            $table->boolean('updates_supported')->default(false);
            $table->string('updates_unavailable_reason', 300)->nullable();
            $table->string('connection_status')->default('unknown');
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->text('connection_error')->nullable();
            $table->string('update_state')->default('idle');
            $table->string('update_version', 100)->nullable();
            $table->timestamp('update_checked_at')->nullable();
            $table->text('update_error')->nullable();
            $table->uuid('status_fence')->nullable();
            $table->uuid('status_check_lease')->nullable();
            $table->timestamp('status_check_expires_at')->nullable()->index();
            $table->timestamp('status_check_due_at')->nullable()->index();
            $table->timestamp('status_check_started_at')->nullable();
            $table->boolean('cloudflare_enabled')->default(false);
            $table->boolean('cloudflare_compatible')->nullable();
            $table->timestamp('cloudflare_checked_at')->nullable();
            $table->json('cloudflare_connector_status')->nullable();
            $table->text('cloudflare_error')->nullable();
            $table->json('resource_status')->nullable();
            $table->timestamps();
        });
        Schema::create('organization_worker_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('worker_connection_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'worker_connection_id'], 'org_worker_assignment_unique');
        });
        Schema::create('worker_bundle_builds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('portal_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->json('parameters');
            $table->string('state')->default('queued');
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
        Schema::create('infrastructure_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('worker_pool_id')->constrained();
            $table->foreignId('provisioning_connector_id')->nullable()->constrained('provisioning_connectors')->nullOnDelete();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('operation', 32)->default('preview');
            $table->string('repository');
            $table->string('workflow');
            $table->string('ref');
            $table->string('environment');
            $table->string('installation_id', 20)->nullable();
            $table->string('commit_sha', 40)->nullable();
            $table->string('profile', 64);
            $table->string('profile_name', 100)->nullable();
            $table->text('profile_payload')->nullable();
            $table->string('provider_package_id', 100)->nullable();
            $table->text('installation_policy')->nullable();
            $table->text('release_snapshot')->nullable();
            $table->string('private_address', 18);
            $table->boolean('preflight');
            $table->unsignedBigInteger('run_id')->nullable();
            $table->string('status', 32);
            $table->string('provisioning_phase', 32)->nullable();
            $table->char('bootstrap_token_hash', 64)->nullable()->index();
            $table->text('bootstrap_token_encrypted')->nullable();
            $table->timestamp('bootstrap_token_expires_at')->nullable();
            $table->timestamp('bootstrap_token_used_at')->nullable();
            $table->string('bundle_state', 16)->default('pending');
            $table->text('bundle_error')->nullable();
            $table->timestamp('operator_failed_at')->nullable();
            $table->string('operator_failure_reason', 500)->nullable();
            $table->string('operator_failure_by')->nullable();
            $table->timestamps();
        });
        Schema::create('infrastructure_run_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('infrastructure_run_id')->constrained('infrastructure_runs')->restrictOnDelete();
            $table->string('phase', 32);
            $table->text('payload');
            $table->timestamp('created_at');
            $table->unique(['infrastructure_run_id', 'phase']);
        });
    }

    /**
     * Drop the worker and infrastructure tables.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['infrastructure_run_events', 'infrastructure_runs', 'worker_bundle_builds', 'organization_worker_assignments',
            'worker_connections', 'worker_pools', 'provisioning_profiles', 'provisioning_profile_catalog',
            'provisioning_connectors', 'provider_sizes', 'provider_size_catalog', 'locations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
