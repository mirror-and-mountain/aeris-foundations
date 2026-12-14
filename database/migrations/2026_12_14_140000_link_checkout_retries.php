<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Retain the identity of each prior checkout when an order is retried.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_purchases', function (Blueprint $table): void {
            $table->unsignedBigInteger('retry_of_purchase_id')->nullable()->unique();
        });
    }

    /**
     * Remove the retry relationship.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_purchases', function (Blueprint $table): void {
            $table->dropUnique(['retry_of_purchase_id']);
            $table->dropColumn('retry_of_purchase_id');
        });
    }
};
