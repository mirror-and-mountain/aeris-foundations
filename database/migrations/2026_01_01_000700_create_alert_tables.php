<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create operator and customer alert preferences, recipient groups and the delivery outbox.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('alert_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('scope', 80);
            $table->json('events');
            $table->timestamps();
            $table->unique(['user_id', 'scope']);
        });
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
        Schema::create('alert_recipient_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('scope')->unique();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('portal_membership_id')->nullable()->constrained('portal_memberships')->cascadeOnDelete();
            $table->string('audience', 20);
            $table->json('recipients');
            $table->json('events');
            $table->timestamps();
        });
        Schema::create('alert_recipient_group_sites', function (Blueprint $table): void {
            $table->foreignId('alert_recipient_group_id')->constrained('alert_recipient_groups', 'id', 'alert_group_sites_group_fk')->cascadeOnDelete();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->primary(['alert_recipient_group_id', 'site_id'], 'alert_recipient_group_sites_primary');
        });
        Schema::create('alert_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('portal_user_id')->nullable()->constrained('portal_users')->cascadeOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('event_key', 64);
            $table->string('delivery_key', 64)->nullable()->unique();
            $table->string('type', 80);
            $table->string('audience', 20)->nullable();
            $table->string('recipient');
            $table->json('context');
            $table->string('state', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->uuid('lease')->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'event_key']);
            $table->unique(['portal_user_id', 'event_key']);
        });
    }

    /**
     * Drop the alert tables.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['alert_deliveries', 'alert_recipient_group_sites', 'alert_recipient_groups',
            'customer_alert_subscription_sites', 'customer_alert_subscriptions', 'alert_subscriptions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
