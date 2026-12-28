<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create plans, orders, purchases, service subscriptions, invoices, offers and plan changes.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('portal_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('service_type', 120)->default('web-hosting')->index();
            $table->string('name', 100);
            $table->boolean('enabled')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('monthly_price')->nullable();
            $table->unsignedBigInteger('yearly_price')->nullable();
            $table->json('environments');
            $table->json('domain_prices')->nullable();
            $table->json('included_domains')->nullable();
            $table->json('applications')->nullable();
            $table->boolean('includes_analytics')->default(false);
            $table->foreignId('provider_size_id')->nullable()->constrained('provider_sizes')->restrictOnDelete();
            $table->string('stripe_product_id')->nullable();
            $table->string('stripe_monthly_price_id')->nullable();
            $table->string('stripe_yearly_price_id')->nullable();
            $table->boolean('stripe_livemode')->nullable();
            $table->timestamp('stripe_synced_at')->nullable();
            $table->timestamps();
        });
        Schema::create('portal_plan_locations', function (Blueprint $table): void {
            $table->foreignId('portal_plan_id')->constrained('portal_plans')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->primary(['portal_plan_id', 'location_id']);
        });
        Schema::create('portal_site_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('portal_user_id')->nullable()->constrained('portal_users')->nullOnDelete();
            $table->foreignId('portal_plan_id')->nullable()->constrained('portal_plans')->nullOnDelete();
            $table->foreignUlid('site_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('slug', 41);
            $table->string('application', 32);
            $table->string('title', 160);
            $table->string('admin_user', 60)->nullable();
            $table->string('admin_email', 254)->nullable();
            $table->json('plan_snapshot');
            $table->string('status', 32)->default('pending');
            $table->string('notification_status', 32)->default('pending');
            $table->text('review_note')->nullable();
            $table->boolean('terms_approval_required')->default(false);
            $table->foreignId('terms_approved_by')->nullable()->constrained('portal_users')->nullOnDelete();
            $table->timestamp('terms_approved_at')->nullable();
            $table->char('approved_terms_token', 64)->nullable();
            $table->timestamp('plan_environments_completed_at')->nullable();
            $table->timestamp('plan_environments_retry_at')->nullable();
            $table->timestamp('billing_deletion_at')->nullable();
            $table->timestamp('billing_operation_started_at')->nullable();
            $table->string('billing_lease_token', 36)->nullable();
            $table->timestamp('billing_lease_expires_at')->nullable();
            $table->timestamp('billing_retry_at')->nullable();
            $table->timestamp('billing_stopped_at')->nullable();
            $table->string('billing_stop_reason', 32)->nullable();
            $table->json('billing_stopped_environments')->nullable();
            $table->text('billing_recovery_note')->nullable();
            $table->timestamps();
        });
        Schema::create('portal_purchases', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('portal_site_request_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('retry_of_purchase_id')->nullable()->unique();
            $table->unsignedBigInteger('worker_connection_id')->nullable();
            $table->string('hold_id', 32)->unique();
            $table->json('hold_environments');
            $table->string('stripe_customer_id')->nullable();
            $table->string('checkout_session_id')->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->text('checkout_description')->nullable();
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
            $table->timestamp('payment_confirmed_at')->nullable();
            $table->timestamp('setup_completed_at')->nullable();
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
        Schema::create('service_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->string('service_type', 120)->index();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('portal_plan_id')->constrained('portal_plans')->restrictOnDelete();
            $table->nullableMorphs('subject');
            $table->string('title', 250);
            $table->string('payment_method', 20)->default('subscription');
            $table->string('stripe_subscription_id')->nullable()->unique();
            $table->string('stripe_product_id')->nullable();
            $table->string('stripe_subscription_status', 32)->nullable();
            $table->string('billing_status', 32)->default('not_configured')->index();
            $table->unsignedSmallInteger('invoice_due_days')->nullable();
            $table->timestamp('billing_issue_at')->nullable();
            $table->timestamp('billing_period_end')->nullable();
            $table->timestamp('cancellation_requested_at')->nullable();
            $table->timestamp('cancellation_effective_at')->nullable();
            $table->string('billing_error', 500)->nullable();
            $table->timestamp('stripe_synced_at')->nullable();
            $table->timestamps();
        });
        Schema::create('portal_billing_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portal_site_request_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('service_subscription_id')->nullable()->constrained('service_subscriptions')->nullOnDelete();
            $table->string('stripe_invoice_id')->unique();
            $table->string('stripe_subscription_id');
            $table->string('status', 32);
            $table->string('collection_method', 32);
            $table->timestamp('due_at')->nullable();
            $table->unsignedBigInteger('amount_due')->default(0);
            $table->char('currency', 3);
            $table->text('hosted_invoice_url')->nullable();
            $table->unsignedBigInteger('stripe_event_created')->nullable();
            $table->timestamps();
            $table->index(['portal_site_request_id', 'status', 'due_at'], 'portal_billing_invoices_request_status_due_index');
        });
        Schema::create('service_offers', function (Blueprint $table): void {
            $table->id();
            $table->string('service_type', 120)->index();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('portal_plan_id')->constrained('portal_plans')->restrictOnDelete();
            $table->foreignId('portal_user_id')->nullable()->constrained('portal_users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('period', 16);
            $table->json('details');
            $table->string('state', 16)->default('open')->index();
            $table->foreignId('portal_purchase_id')->nullable()->constrained('portal_purchases')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('service_plan_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('portal_site_request_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_plan_id')->nullable()->constrained('portal_plans')->nullOnDelete();
            $table->foreignId('to_plan_id')->nullable()->constrained('portal_plans')->nullOnDelete();
            $table->json('previous_terms');
            $table->json('terms');
            $table->string('method', 16);
            $table->foreignId('destination_worker_id')->nullable()->constrained('worker_connections')->nullOnDelete();
            $table->foreignUuid('site_recovery_id')->nullable()->constrained('site_recoveries')->nullOnDelete();
            $table->json('progress')->nullable();
            $table->string('state', 16)->index();
            $table->text('error')->nullable();
            $table->string('requested_by', 16);
            $table->string('requested_by_id', 64)->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Drop the customer service tables.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['service_plan_changes', 'service_offers', 'portal_billing_invoices', 'service_subscriptions', 'portal_stripe_events',
            'portal_purchases', 'portal_site_requests', 'portal_plan_locations', 'portal_plans'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
