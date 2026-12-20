<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist the hosting-size identity submitted to the worker.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('demo_requests', function (Blueprint $table): void {
            $table->string('worker_size_id', 64)->nullable();
        });
    }

    /**
     * Remove the hosting-size identity snapshot.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('demo_requests', function (Blueprint $table): void {
            $table->dropColumn('worker_size_id');
        });
    }
};
