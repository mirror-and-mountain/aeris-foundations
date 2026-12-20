<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bind a pool to the machine size its workers must enforce.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('worker_pools', function (Blueprint $table): void {
            $table->foreignId('provider_size_id')->nullable()->constrained('provider_sizes')->restrictOnDelete();
        });
    }

    /**
     * Remove the machine-size association.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('worker_pools', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('provider_size_id');
        });
    }
};
