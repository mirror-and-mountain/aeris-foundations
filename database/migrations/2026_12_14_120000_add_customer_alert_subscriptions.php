<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create customer subscriptions and add customer recipients to the shared outbox.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('customer_alert_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portal_membership_id')->unique()->constrained('portal_memberships')->cascadeOnDelete();
            $table->json('events');
            $table->timestamps();
        });
        Schema::create('customer_alert_subscription_sites', function (Blueprint $table): void {
            $table->foreignId('customer_alert_subscription_id')->constrained('customer_alert_subscriptions', 'id', 'customer_alert_sites_subscription_fk')->cascadeOnDelete();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->primary(['customer_alert_subscription_id', 'site_id'], 'customer_alert_sites_primary');
        });
        Schema::table('alert_deliveries', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->change();
            $table->foreignId('portal_user_id')->nullable()->constrained('portal_users')->cascadeOnDelete();
            $table->unique(['portal_user_id', 'event_key']);
        });
    }

    /**
     * Remove customer alert records while preserving operator deliveries.
     *
     * @return void
     */
    public function down(): void
    {
        DB::table('alert_deliveries')->whereNotNull('portal_user_id')->delete();
        Schema::table('alert_deliveries', function (Blueprint $table): void {
            $table->dropUnique(['portal_user_id', 'event_key']);
            $table->dropConstrainedForeignId('portal_user_id');
            $table->foreignId('user_id')->nullable(false)->change();
        });
        Schema::dropIfExists('customer_alert_subscription_sites');
        Schema::dropIfExists('customer_alert_subscriptions');
    }
};
