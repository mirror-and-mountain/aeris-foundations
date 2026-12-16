<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Columns moved from site requests to their service subscription.
     *
     * @var array<int, string>
     */
    private array $moved = ['payment_method', 'stripe_subscription_id', 'stripe_product_id', 'stripe_subscription_status',
        'billing_status', 'invoice_due_days', 'billing_issue_at', 'billing_period_end', 'cancellation_requested_at',
        'cancellation_effective_at', 'billing_error'];

    /**
     * Create generic service subscriptions and move subscription billing state off site requests.
     *
     * @return void
     */
    public function up(): void
    {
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
        Schema::table('portal_billing_invoices', function (Blueprint $table): void {
            $table->unsignedBigInteger('portal_site_request_id')->nullable()->change();
            $table->foreignId('service_subscription_id')->nullable()->after('portal_site_request_id')
                ->constrained('service_subscriptions')->nullOnDelete();
        });
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->dropIndex(['stripe_subscription_id']);
        });
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->dropColumn($this->moved);
        });
    }

    /**
     * Restore request billing columns and remove service subscriptions.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->string('payment_method', 20)->default('subscription');
            $table->string('stripe_subscription_id')->nullable()->index();
            $table->string('stripe_product_id')->nullable();
            $table->string('stripe_subscription_status', 32)->nullable();
            $table->string('billing_status', 32)->default('not_configured');
            $table->unsignedSmallInteger('invoice_due_days')->nullable();
            $table->timestamp('billing_issue_at')->nullable();
            $table->timestamp('billing_period_end')->nullable();
            $table->timestamp('cancellation_requested_at')->nullable();
            $table->timestamp('cancellation_effective_at')->nullable();
            $table->string('billing_error', 500)->nullable();
        });
        Schema::table('portal_billing_invoices', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('service_subscription_id');
        });
        Schema::dropIfExists('service_subscriptions');
    }
};
