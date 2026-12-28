<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create customer accounts, memberships, invitations, SSH keys and verified Stripe customers.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('portal_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->string('email', 254)->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('portal_password_reset_tokens', function (Blueprint $table): void {
            $table->string('email', 254)->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('portal_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('portal_user_id')->constrained('portal_users')->cascadeOnDelete();
            $table->string('role', 32);
            $table->string('analytics_access', 8)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'portal_user_id']);
        });
        Schema::create('portal_membership_sites', function (Blueprint $table): void {
            $table->foreignId('portal_membership_id')->constrained('portal_memberships')->cascadeOnDelete();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->primary(['portal_membership_id', 'site_id']);
        });
        Schema::create('portal_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('issuer_type', 16)->default('customer');
            $table->foreignId('invited_by')->nullable()->constrained('portal_users')->nullOnDelete();
            $table->foreignId('operator_invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email', 254);
            $table->string('role', 32);
            $table->json('site_ids');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('portal_ssh_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portal_user_id')->constrained('portal_users')->cascadeOnDelete();
            $table->foreignId('site_environment_id')->constrained()->cascadeOnDelete();
            $table->json('public_keys');
            $table->timestamps();
            $table->unique(['portal_user_id', 'site_environment_id']);
        });
        Schema::create('portal_billing_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->string('stripe_customer_id')->index();
            $table->timestamps();
        });
        Schema::create('portal_stripe_customers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portal_user_id')->constrained('portal_users')->cascadeOnDelete();
            $table->string('stripe_customer_id')->unique();
            $table->string('verified_email', 254);
            $table->timestamps();
            $table->unique(['portal_user_id', 'verified_email']);
        });
    }

    /**
     * Drop the customer portal tables.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['portal_stripe_customers', 'portal_billing_accounts', 'portal_ssh_keys', 'portal_invitations',
            'portal_membership_sites', 'portal_memberships', 'portal_password_reset_tokens', 'portal_users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
