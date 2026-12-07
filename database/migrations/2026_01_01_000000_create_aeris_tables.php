<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the complete Aeris v1 schema on the application's default connection.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->string('role')->default('view_only');
            $table->timestamps();
        });
        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
        Schema::create('organizations', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->unsignedInteger('domain_limit')->nullable();
            $table->unsignedInteger('site_limit')->nullable();
            $table->timestamps();
        });
        Schema::create('portal_organization_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'organization_id'], 'portal_org_assignment_unique');
        });
        Schema::create('worker_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('url', 2048);
            $table->text('token');
            $table->string('server_label', 120)->nullable();
            $table->json('tags')->nullable();
            $table->timestamps();
        });
        Schema::create('organization_worker_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('worker_connection_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'worker_connection_id'], 'org_worker_assignment_unique');
        });
        Schema::create('organization_domains', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('hostname', 233);
            $table->text('verification_token');
            $table->string('verified_hostname', 233)->nullable()->unique();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'hostname']);
        });
        Schema::create('portal_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('portal_name', 80);
            $table->string('palette', 20);
            $table->string('logo_path')->nullable();
            $table->boolean('organizations_enabled')->nullable();
            $table->boolean('local_site_creation_enabled')->nullable();
            $table->string('base_domain', 233)->nullable();
            $table->timestamps();
        });
        Schema::create('sites', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 41)->unique();
            $table->string('title');
            $table->foreignId('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('organization_domain_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->json('sync_templates')->nullable();
            $table->timestamp('sync_applied_at')->nullable();
            $table->text('sync_error')->nullable();
            $table->timestamps();
        });
        Schema::create('site_environments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->string('name', 32);
            $table->string('title')->nullable();
            $table->string('worker_site_slug', 41)->nullable();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('worker_claim_confirmed')->default(true);
            $table->unsignedInteger('port')->nullable();
            $table->string('url', 261)->nullable();
            $table->string('pending_url', 261)->nullable();
            $table->string('status');
            $table->text('error')->nullable();
            $table->unsignedBigInteger('status_revision')->default(0);
            $table->boolean('worker_deletion_pending')->default(false);
            $table->string('worker_action_pending', 16)->nullable();
            $table->timestamps();
            $table->unique(['site_id', 'name']);
        });
        Schema::create('site_address_claims', function (Blueprint $table): void {
            $table->id();
            $table->string('hostname', 253)->unique();
            $table->foreignId('site_environment_id')->constrained()->cascadeOnDelete();
        });
        Schema::create('site_ssh_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_environment_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('private_key');
            $table->text('public_key');
            $table->string('fingerprint');
            $table->string('state')->default('pending');
            $table->text('error')->nullable();
            $table->timestamp('rotated_at')->nullable();
            $table->timestamp('rotate_after')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('site_sync_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            $table->string('destination');
            $table->string('state')->default('queued');
            $table->boolean('temporary_ssh')->default(false);
            $table->boolean('cancel_requested')->default(false);
            $table->boolean('ssh_restored')->default(false);
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'state']);
        });
        Schema::create('cloudflare_hostnames', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_domain_id')->unique()->constrained()->restrictOnDelete();
            $table->char('zone_id', 32);
            $table->uuid('request_key')->unique();
            $table->uuid('remote_id')->nullable();
            $table->string('state', 32);
            $table->timestamps();
            $table->unique(['zone_id', 'remote_id']);
        });
        Schema::create('cloudflare_tunnels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('worker_connection_id')->unique()->constrained()->restrictOnDelete();
            $table->char('account_id', 32);
            $table->uuid('request_key')->unique();
            $table->string('name', 64)->unique();
            $table->uuid('remote_id')->nullable();
            $table->string('state', 32);
            $table->timestamps();
            $table->unique(['account_id', 'remote_id']);
        });
        Schema::create('integrations', function (Blueprint $table): void {
            $table->id();
            $table->string('provider')->unique();
            $table->boolean('enabled')->default(false);
            $table->text('credentials')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });
        Schema::create('cloudflare_deployments', function (Blueprint $table): void {
            $table->id();
            $table->string('worker_key')->unique();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('account_id', 32);
            $table->string('zone_id', 32);
            $table->uuid('tunnel_id')->nullable();
            $table->string('name');
            $table->string('state')->default('creating');
            $table->text('error')->nullable();
            $table->timestamps();
        });
        Schema::create('cloudflare_routes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cloudflare_deployment_id')->constrained()->restrictOnDelete();
            $table->foreignId('site_environment_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind')->default('site');
            $table->string('hostname')->unique();
            $table->string('origin');
            $table->json('origin_request')->nullable();
            $table->string('dns_id')->nullable();
            $table->string('state')->default('pending');
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Remove v1 tables in dependency order.
     *
     * @return void
     */
    public function down(): void
    {
        foreach ([
            'cloudflare_routes', 'cloudflare_deployments', 'integrations', 'cloudflare_tunnels', 'cloudflare_hostnames',
            'site_sync_runs', 'site_ssh_credentials', 'site_address_claims', 'site_environments', 'sites',
            'portal_settings',
            'organization_domains', 'organization_worker_assignments', 'worker_connections',
            'portal_organization_assignments', 'organizations', 'sessions',
            'password_reset_tokens', 'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
