<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store pending identities using the model's authenticated encryption.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->text('pending_tls_renewal')->nullable();
        });
    }

    /**
     * Remove pending renewal storage.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('worker_connections', fn (Blueprint $table) => $table->dropColumn('pending_tls_renewal'));
    }
};
