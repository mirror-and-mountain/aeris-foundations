<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link each plan to its Stripe product and recurring prices.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->string('stripe_product_id')->nullable()->after('included_domains');
            $table->string('stripe_monthly_price_id')->nullable()->after('stripe_product_id');
            $table->string('stripe_yearly_price_id')->nullable()->after('stripe_monthly_price_id');
            $table->boolean('stripe_livemode')->nullable()->after('stripe_yearly_price_id');
            $table->timestamp('stripe_synced_at')->nullable()->after('stripe_livemode');
        });
    }

    /**
     * Remove plan Stripe links.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->dropColumn(['stripe_product_id', 'stripe_monthly_price_id', 'stripe_yearly_price_id', 'stripe_livemode', 'stripe_synced_at']);
        });
    }
};
