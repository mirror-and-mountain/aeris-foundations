<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist request subscriptions, cancellation timing and site-retention state.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->string('stripe_subscription_id')->nullable()->index();
            $table->string('stripe_subscription_status', 32)->nullable();
            $table->string('billing_status', 32)->default('not_configured');
            $table->unsignedSmallInteger('invoice_due_days')->nullable();
            $table->timestamp('billing_issue_at')->nullable();
            $table->timestamp('billing_period_end')->nullable();
            $table->timestamp('cancellation_requested_at')->nullable();
            $table->timestamp('cancellation_effective_at')->nullable();
            $table->timestamp('billing_deletion_at')->nullable();
            $table->timestamp('billing_operation_started_at')->nullable();
            $table->string('billing_lease_token', 36)->nullable();
            $table->timestamp('billing_lease_expires_at')->nullable();
            $table->timestamp('billing_retry_at')->nullable();
            $table->timestamp('billing_stopped_at')->nullable();
            $table->string('billing_stop_reason', 32)->nullable();
            $table->json('billing_stopped_environments')->nullable();
            $table->text('billing_recovery_note')->nullable();
        });
        Schema::create('portal_billing_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portal_site_request_id')->constrained()->restrictOnDelete();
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
    }

    /**
     * Remove request billing state.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('portal_billing_invoices');
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->dropIndex(['stripe_subscription_id']);
            $table->dropColumn([
                'stripe_subscription_id', 'stripe_subscription_status', 'billing_status', 'billing_issue_at',
                'billing_period_end', 'cancellation_requested_at', 'cancellation_effective_at', 'billing_deletion_at',
                'invoice_due_days', 'billing_operation_started_at', 'billing_lease_token', 'billing_lease_expires_at',
                'billing_retry_at', 'billing_stopped_at', 'billing_stop_reason', 'billing_stopped_environments',
                'billing_recovery_note',
            ]);
        });
    }
};
