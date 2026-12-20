<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Allow plans to record a draft machine-size selection.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->foreignId('provider_size_id')->nullable()->constrained('provider_sizes')->restrictOnDelete();
        });
    }

    /**
     * Remove the draft association.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('provider_size_id');
        });
    }
};
