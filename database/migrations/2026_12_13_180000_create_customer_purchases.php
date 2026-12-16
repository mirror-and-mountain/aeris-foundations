<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist payment identity, checkout ownership and idempotent event processing.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('portal_billing_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->string('stripe_customer_id')->unique();
            $table->timestamps();
        });
        Schema::create('portal_purchases', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('portal_site_request_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('worker_connection_id')->nullable();
            $table->string('hold_id', 32)->unique();
            $table->json('hold_environments');
            $table->string('stripe_customer_id')->nullable();
            $table->string('checkout_session_id')->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->string('stripe_subscription_id')->nullable();
            $table->string('reserved_slug', 41)->nullable()->unique();
            $table->text('admin_password')->nullable();
            $table->string('state', 32)->default('selecting');
            $table->boolean('hold_release_pending')->default(false);
            $table->string('lease_token', 36)->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->text('recovery_note')->nullable();
            $table->string('notification_status', 32)->default('pending');
            $table->timestamp('checkout_expires_at')->nullable();
            $table->timestamp('stripe_session_expires_at')->nullable();
            $table->timestamp('hold_expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('portal_stripe_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('event_type');
            $table->string('checkout_session_id')->nullable()->index();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Remove payment state.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('portal_stripe_events');
        Schema::dropIfExists('portal_purchases');
        Schema::dropIfExists('portal_billing_accounts');
    }
};
