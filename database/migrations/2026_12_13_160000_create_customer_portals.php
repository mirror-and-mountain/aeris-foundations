<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create customer identities, memberships, invitations, plans and requests.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->boolean('customer_portals_enabled')->default(false);
        });
        Schema::create('portal_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->string('email', 254)->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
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
            $table->foreignId('invited_by')->nullable()->constrained('portal_users')->nullOnDelete();
            $table->string('email', 254);
            $table->string('role', 32);
            $table->json('site_ids');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('portal_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->boolean('enabled')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('monthly_price')->nullable();
            $table->unsignedBigInteger('yearly_price')->nullable();
            $table->json('environments');
            $table->timestamps();
        });
        Schema::create('portal_site_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('portal_user_id')->nullable()->constrained('portal_users')->nullOnDelete();
            $table->foreignId('portal_plan_id')->nullable()->constrained('portal_plans')->nullOnDelete();
            $table->foreignUlid('site_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('slug', 41);
            $table->string('title', 160);
            $table->string('admin_user', 60);
            $table->string('admin_email', 254);
            $table->json('plan_snapshot');
            $table->string('status', 32)->default('pending');
            $table->string('notification_status', 32)->default('pending');
            $table->text('review_note')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Remove customer-only data and its feature toggle.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('portal_site_requests');
        Schema::dropIfExists('portal_plans');
        Schema::dropIfExists('portal_invitations');
        Schema::dropIfExists('portal_membership_sites');
        Schema::dropIfExists('portal_memberships');
        Schema::dropIfExists('portal_password_reset_tokens');
        Schema::dropIfExists('portal_users');
        Schema::table('portal_settings', fn (Blueprint $table) => $table->dropColumn('customer_portals_enabled'));
    }
};
