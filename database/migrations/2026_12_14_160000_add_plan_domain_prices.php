<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store optional per-environment domain prices with each plan.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->json('domain_prices')->nullable();
        });
    }

    /**
     * Remove the domain price configuration.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->dropColumn('domain_prices');
        });
    }
};
