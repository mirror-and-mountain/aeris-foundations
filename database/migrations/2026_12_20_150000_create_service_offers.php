<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store operator-prepared service orders that an organization owner reviews and pays for by card.
     *
     * @return void
     */
    public function up(): void
    {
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
    }

    /**
     * Remove operator-prepared service orders.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('service_offers');
    }
};
