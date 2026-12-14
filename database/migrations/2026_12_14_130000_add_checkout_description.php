<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshot descriptions for new checkouts without changing retries of existing sessions.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_purchases', function (Blueprint $table): void {
            $table->text('checkout_description')->nullable();
        });
    }

    /**
     * Remove the optional checkout description.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_purchases', function (Blueprint $table): void {
            $table->dropColumn('checkout_description');
        });
    }
};
