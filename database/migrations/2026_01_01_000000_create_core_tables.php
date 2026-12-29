<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create operator accounts, organisations, integrations, feature settings and API delivery tables.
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
        Schema::create('integrations', function (Blueprint $table): void {
            $table->id();
            $table->string('provider')->unique();
            $table->boolean('enabled')->default(false);
            $table->text('credentials')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });
        Schema::create('organizations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->unsignedInteger('domain_limit')->nullable();
            $table->unsignedInteger('site_limit')->nullable();
            $table->boolean('allow_customer_ssh')->default(false);
            $table->boolean('allow_customer_vscode')->default(false);
            $table->boolean('require_customer_mfa')->default(false);
            $table->string('billing_name', 100)->nullable();
            $table->string('billing_email', 254)->nullable();
            $table->string('billing_address_line1', 200)->nullable();
            $table->string('billing_address_line2', 200)->nullable();
            $table->string('billing_city', 100)->nullable();
            $table->string('billing_postal_code', 20)->nullable();
            $table->string('billing_state', 100)->nullable();
            $table->char('billing_country', 2)->nullable();
            $table->timestamp('billing_contact_updated_at')->nullable();
            $table->timestamp('billing_contact_synced_at')->nullable();
            $table->timestamps();
        });
        Schema::create('organization_domains', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->string('hostname', 233);
            $table->text('verification_token');
            $table->string('verified_hostname', 233)->nullable()->unique();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'hostname']);
        });
        Schema::create('portal_organization_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'organization_id'], 'portal_org_assignment_unique');
        });
        Schema::create('feature_configurations', function (Blueprint $table): void {
            $table->id();
            $table->string('feature', 120);
            $table->string('scope_key', 48);
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('settings');
            $table->timestamps();
            $table->unique(['feature', 'scope_key']);
        });
        Schema::create('instance_currency', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('currency', 3);
            $table->timestamp('locked_at')->nullable();
        });
        DB::table('instance_currency')->insert(['id' => 1, 'currency' => 'USD']);
        Schema::create('api_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('label', 100);
            $table->string('token_hash', 64)->unique();
            $table->string('prefix', 14);
            $table->json('abilities');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('rotated_at')->nullable();
            $table->timestamps();
        });
        Schema::create('webhook_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('label', 100);
            $table->string('url', 2048);
            $table->json('events');
            $table->text('signing_secret');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 80);
            $table->longText('payload');
            $table->timestamp('created_at');
        });
        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('webhook_endpoint_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('webhook_event_id')->constrained()->cascadeOnDelete();
            $table->string('state', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->uuid('lease')->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['webhook_endpoint_id', 'webhook_event_id'], 'webhook_delivery_event');
        });
        Schema::create('queue_worker_heartbeats', function (Blueprint $table): void {
            $table->uuid('worker_id');
            $table->string('connection');
            $table->string('queue');
            $table->string('host_signature', 64);
            $table->unsignedInteger('pid');
            $table->string('process_token')->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamp('busy_until')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->primary(['worker_id', 'connection', 'queue']);
            $table->index(['connection', 'queue', 'last_seen_at']);
        });
        Schema::create('operation_attempts', function (Blueprint $table): void {
            $table->id();
            $table->string('operation_type', 32);
            $table->string('operation_id', 64);
            $table->uuid('worker_id')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['operation_type', 'operation_id', 'finished_at']);
        });
    }

    /**
     * Drop the core tables.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['operation_attempts', 'queue_worker_heartbeats', 'webhook_deliveries', 'webhook_events', 'webhook_endpoints', 'api_tokens',
            'instance_currency', 'feature_configurations', 'portal_organization_assignments', 'organization_domains',
            'organizations', 'integrations', 'sessions', 'password_reset_tokens', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
