<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record the Stripe product for an invoice order's subscription and Stripe's last setup error.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->string('stripe_product_id')->nullable()->after('stripe_subscription_id');
            $table->string('billing_error', 500)->nullable()->after('billing_recovery_note');
        });
    }

    /**
     * Remove the Stripe product and setup error columns.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->dropColumn(['stripe_product_id', 'billing_error']);
        });
    }
};
