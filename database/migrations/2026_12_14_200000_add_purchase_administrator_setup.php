<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Defer purchase administrator details until confirmed payment.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->string('admin_user', 60)->nullable()->change();
            $table->string('admin_email', 254)->nullable()->change();
        });
        Schema::table('portal_purchases', function (Blueprint $table): void {
            $table->timestamp('payment_confirmed_at')->nullable();
            $table->timestamp('setup_completed_at')->nullable();
        });
    }

    /**
     * Remove setup timestamps while preserving incomplete orders and nullable details.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_purchases', function (Blueprint $table): void {
            $table->dropColumn(['payment_confirmed_at', 'setup_completed_at']);
        });
    }
};
