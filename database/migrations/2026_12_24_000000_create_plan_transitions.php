<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record operator-defined plan-change policies without changing existing subscriptions.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('plan_transitions', function (Blueprint $table): void {
            $table->id();
            $table->string('service_type', 120);
            $table->foreignId('from_plan_id')->constrained('portal_plans')->cascadeOnDelete();
            $table->foreignId('to_plan_id')->constrained('portal_plans')->cascadeOnDelete();
            $table->string('timing', 16);
            $table->timestamps();
            $table->unique(['from_plan_id', 'to_plan_id']);
        });
    }

    /**
     * Remove the plan-change policy catalog.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('plan_transitions');
    }
};
