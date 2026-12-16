<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist opt-in subscriptions, an email outbox and worker monitoring preferences.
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
        Schema::create('alert_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('event_key', 64);
            $table->string('type', 80);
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
        });
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->boolean('uptime_enabled')->default(false);
            $table->uuid('uptime_token')->nullable();
            $table->unsignedBigInteger('uptime_sequence')->default(0);
            $table->json('uptime_status')->nullable();
            $table->string('uptime_error')->nullable();
        });
    }

    /**
     * Remove alert records without changing environments or mail transport settings.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->dropColumn(['uptime_enabled', 'uptime_token', 'uptime_sequence', 'uptime_status', 'uptime_error']);
        });
        Schema::dropIfExists('alert_deliveries');
        Schema::dropIfExists('alert_subscriptions');
    }
};
