<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add optional per-hosting-size limits.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('provider_sizes', function (Blueprint $table): void {
            $table->json('hosting_size_limits')->nullable();
        });
    }

    /**
     * Remove per-hosting-size limits.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('provider_sizes', function (Blueprint $table): void {
            $table->dropColumn('hosting_size_limits');
        });
    }
};
